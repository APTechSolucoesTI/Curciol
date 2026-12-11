-- =====================================================================
-- Curciol - Sincronizacao de contatos com o APMail (11/12/2026)
-- Banco: escritorio | PostgreSQL. Pode rodar mais de uma vez. Rollback comentado no fim.
--
-- A Curciol e a fonte: ao salvar ou excluir uma pessoa, o cadastro (nome, e-mail, telefone e os contatos da aba
-- Contatos) vai na hora para o APMail (ApmailContatoService), pela API do APMail com o token do escritorio
-- (permissao contacts:write). No APMail o contato fica vinculado e espelhado; o vinculo com um contato avulso que ja
-- existia la e feito pelo e-mail.
--
-- 1. escritorio.apmail_contatos_grupos: grupos de pessoas enviados (ids de grupo separados por virgula; padrao 2 =
--    Cliente). Configurado na tela "Integracao contatos APMail".
-- 2. apmail_contato_log: uma linha por envio de uma pessoa (resultado, contato no APMail, conflitos, mensagem).
--    Sem FK para pessoa: o envio da exclusao tambem fica registrado.
-- 3. apmail_contato_view: as pessoas dos grupos configurados (e as que ja foram enviadas) com o ultimo envio.
--    Base da tela.
-- 4. Programas ApmailContatoList (tela) e ApmailContatoFormView (lupa) para os grupos Admin e Configuracoes.
-- =====================================================================

BEGIN;

ALTER TABLE escritorio ADD COLUMN IF NOT EXISTS apmail_contatos_grupos text NOT NULL DEFAULT '2';
COMMENT ON COLUMN escritorio.apmail_contatos_grupos IS 'Grupos de pessoas (ids separados por virgula) enviados como contatos ao APMail; padrao 2 = Cliente';

CREATE TABLE IF NOT EXISTS apmail_contato_log (
    id                bigserial PRIMARY KEY,
    pessoa_id         integer NOT NULL,
    origem            varchar(30) NOT NULL,
    operacao          varchar(20) NOT NULL,
    situacao          varchar(20) NOT NULL,
    apmail_contato_id uuid,
    emails            text,
    conflitos         text,
    http_status       integer,
    mensagem          text,
    data_criacao      timestamp NOT NULL DEFAULT now(),
    usuario_id        integer
);
CREATE INDEX IF NOT EXISTS idx_apmail_contato_log_pessoa ON apmail_contato_log (pessoa_id, id DESC);
COMMENT ON TABLE apmail_contato_log IS 'Envios de contatos ao APMail (ApmailContatoService), um por pessoa e tentativa';

-- o escritorio da integracao: o primeiro com token do APMail (o mesmo de ApmailApiService::escritorio fora de sessao)
CREATE OR REPLACE VIEW apmail_contato_view AS
WITH cfg AS (
    SELECT string_to_array(regexp_replace(COALESCE(e.apmail_contatos_grupos, '2'), '\s', '', 'g'), ',') AS grupos
      FROM escritorio e
     ORDER BY (COALESCE(e.token_apmail, '') = ''), e.id
     LIMIT 1
)
SELECT p.id,
       p.nome,
       p.cpf_cnpj,
       p.email,
       p.telefone,
       (SELECT string_agg(g.nome, ', ' ORDER BY g.nome) FROM pessoa_grupo pg JOIN grupo g ON g.id = pg.grupo_id WHERE pg.pessoa_id = p.id) AS grupos,
       (SELECT count(*) FROM pessoa_contato c WHERE c.pessoa_id = p.id AND c.representante_id IS NULL AND COALESCE(btrim(c.email), '') <> '') AS contatos_com_email,
       ult.data_criacao      AS ultima_sincronizacao,
       ult.operacao          AS ultima_operacao,
       ult.situacao          AS situacao,
       ult.mensagem          AS mensagem,
       ult.apmail_contato_id AS apmail_contato_id
  FROM pessoa p
  LEFT JOIN LATERAL (
        SELECT l.* FROM apmail_contato_log l WHERE l.pessoa_id = p.id ORDER BY l.id DESC LIMIT 1
  ) ult ON TRUE
 WHERE EXISTS (SELECT 1 FROM pessoa_grupo pg, cfg WHERE pg.pessoa_id = p.id AND pg.grupo_id::text = ANY (cfg.grupos))
    OR ult.apmail_contato_id IS NOT NULL;

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) + 1 FROM system_program), 'Integração Contatos APMail', 'ApmailContatoList'
 WHERE NOT EXISTS (SELECT 1 FROM system_program WHERE controller = 'ApmailContatoList');

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) + 1 FROM system_program), 'Contato APMail (visualização)', 'ApmailContatoFormView'
 WHERE NOT EXISTS (SELECT 1 FROM system_program WHERE controller = 'ApmailContatoFormView');

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.id, p.id), g.id, p.id
  FROM system_group g
  JOIN system_program p ON p.controller IN ('ApmailContatoList', 'ApmailContatoFormView')
 WHERE g.name IN ('Admin', 'Configurações')
   AND NOT EXISTS (SELECT 1 FROM system_group_program gp WHERE gp.system_group_id = g.id AND gp.system_program_id = p.id);

COMMIT;

-- =====================================================================
-- ROLLBACK
-- =====================================================================
-- DELETE FROM system_group_program WHERE system_program_id IN (SELECT id FROM system_program WHERE controller IN ('ApmailContatoList', 'ApmailContatoFormView'));
-- DELETE FROM system_program WHERE controller IN ('ApmailContatoList', 'ApmailContatoFormView');
-- DROP VIEW IF EXISTS apmail_contato_view;
-- DROP TABLE IF EXISTS apmail_contato_log;
-- ALTER TABLE escritorio DROP COLUMN IF EXISTS apmail_contatos_grupos;
