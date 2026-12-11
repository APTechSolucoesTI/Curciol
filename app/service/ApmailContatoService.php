<?php
/**
 * Contatos da Curciol no APMail (11/12/2026). A Curciol e a fonte: ao salvar ou excluir uma pessoa, o cadastro vai na
 * hora para o APMail, que mantem um contato espelhado e vinculado a ela.
 *
 *   PUT    {url}/api/integrations/contacts/curciol/{pessoa_id}   cria, atualiza ou vincula (pelo e-mail) o contato
 *   DELETE {url}/api/integrations/contacts/curciol/{pessoa_id}   desvincula (o contato continua no APMail, editavel)
 *   POST   {url}/api/integrations/contacts/curciol               ate 50 pessoas por chamada ("Sincronizar todos")
 *   GET    {url}/api/integrations/contacts/curciol/{pessoa_id}   como o contato esta no APMail (lupa da tela)
 *   Authorization: Bearer {escritorio.token_apmail} com a permissao contacts:write ("Sincronizar contatos").
 *
 * O que vai: nome, e-mail e telefone dos Dados cadastrais (o principal) e os e-mails e telefones da aba Contatos, com a
 * descricao como rotulo. Contatos que vieram do representante legal (representante_id) nao vao: sao do cadastro do
 * representante. So as pessoas dos grupos configurados (escritorio.apmail_contatos_grupos; padrao Cliente); quem sai
 * dos grupos e desvinculado no APMail.
 *
 * O APMail e idempotente (mesmo cadastro = nada muda), nunca apaga contato nem e-mail digitado la, e um e-mail que ja
 * e de outro contato fica como conflito (registrado no log). Como no APChat, so a producao grava (AmbienteService): a
 * homologacao nunca mexe nos contatos reais. Falha no APMail nunca impede salvar a pessoa: fica ERRO no log e o
 * "Sincronizar todos" da tela refaz.
 */
class ApmailContatoService
{
    const ORIGEM_API = 'curciol';
    const ROTULO = 'Curciol';
    const ROTA = '/api/integrations/contacts/curciol';
    const TAMANHO_LOTE_API = 50;
    const GRUPOS_PADRAO = '2';
    const TIMEOUT_CONEXAO = 5;
    const TIMEOUT_TOTAL = 10;

    private static $database = 'escritorio';

    /**
     * Substitui a chamada HTTP (testes). Recebe (metodo, url, token, corpo|null) e devolve ['status' => int,
     * 'corpo' => string, 'erro' => string].
     *
     * @var callable|null
     */
    private static $transporte = null;

    public static function usarTransporte(?callable $transporte): void
    {
        self::$transporte = $transporte;
    }

    // =================================================================
    // Configuracao
    // =================================================================

    /** Grupos enviados (ids). Usa a transacao aberta. */
    public static function grupos(): array
    {
        $texto = TTransaction::get()->query(
            "SELECT apmail_contatos_grupos FROM escritorio ORDER BY (COALESCE(token_apmail, '') = ''), id LIMIT 1")->fetchColumn();
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($texto ?: self::GRUPOS_PADRAO))))));
        return $ids ?: [(int) self::GRUPOS_PADRAO];
    }

    /** Grava os grupos enviados (tela). Usa a transacao aberta. */
    public static function salvarGrupos(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids)
        {
            throw new Exception('Escolha ao menos um grupo de pessoas.');
        }
        TTransaction::get()->prepare('UPDATE escritorio SET apmail_contatos_grupos = ?')->execute([implode(',', $ids)]);
    }

    private static function podeGravar(): bool
    {
        return self::$transporte !== null || AmbienteService::producao();
    }

    /** [url, token] da integracao; token vazio = integracao desligada. Usa a transacao aberta. */
    private static function conexao(): array
    {
        $escritorio = ApmailApiService::escritorio();
        return [ApmailApiService::url($escritorio), trim((string) ($escritorio->token_apmail ?? ''))];
    }

    /** Motivo de a integracao nao enviar, ou null quando envia. Usa a transacao aberta. */
    public static function desligada(): ?string
    {
        if (!self::podeGravar())
        {
            return 'Integração com o APMail desligada na homologação: nada foi enviado.';
        }
        return self::conexao()[1] === '' ? 'Integração com o APMail desligada (escritório sem token): nada foi enviado.' : null;
    }

    // =================================================================
    // O que vai para o APMail
    // =================================================================

    /** A pessoa esta em algum grupo enviado? Usa a transacao aberta. */
    public static function elegivel(int $pessoa_id): bool
    {
        $grupos = self::grupos();
        $st = TTransaction::get()->prepare('SELECT 1 FROM pessoa_grupo WHERE pessoa_id = ? AND grupo_id IN (' . implode(',', $grupos) . ') LIMIT 1');
        $st->execute([$pessoa_id]);
        return (bool) $st->fetchColumn();
    }

    /**
     * Contato no formato da API do APMail; null quando a pessoa nao existe. Usa a transacao aberta.
     *
     * @return array|null {name, emails: [{email, label, is_primary}], phones: [{number, label, is_primary}]}
     */
    public static function montarContato(int $pessoa_id): ?array
    {
        $conn = TTransaction::get();
        $st = $conn->prepare('SELECT nome, email, telefone FROM pessoa WHERE id = ?');
        $st->execute([$pessoa_id]);
        $pessoa = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pessoa)
        {
            return null;
        }
        // principal primeiro; contatos do representante legal ficam no cadastro dele
        $st = $conn->prepare("SELECT descricao, nome, telefone, email, principal FROM pessoa_contato
                               WHERE pessoa_id = ? AND representante_id IS NULL ORDER BY (principal = 'S') DESC, id");
        $st->execute([$pessoa_id]);
        $contatos = $st->fetchAll(PDO::FETCH_ASSOC);

        $emails = [];
        $telefones = [];
        $addEmail = function ($email, string $rotulo, bool $principal) use (&$emails) {
            $email = mb_strtolower(trim((string) $email));
            if ($email === '' || isset($emails[$email])) { return; }
            $emails[$email] = ['email' => $email, 'label' => mb_substr($rotulo, 0, 80), 'is_primary' => $principal];
        };
        $addTelefone = function ($telefone, string $rotulo, bool $principal) use (&$telefones) {
            $numero = PessoaContatoService::telefoneValido($telefone);
            if ($numero === null || isset($telefones[$numero])) { return; }
            $telefones[$numero] = ['number' => '+55' . $numero, 'label' => mb_substr($rotulo, 0, 80), 'is_primary' => $principal];
        };
        $addEmail($pessoa['email'], 'Principal', trim((string) $pessoa['email']) !== '');
        $addTelefone($pessoa['telefone'], 'Principal', true);
        foreach ($contatos as $c)
        {
            $rotulo = trim((string) ($c['descricao'] ?: $c['nome']));
            $addEmail($c['email'], $rotulo, false);
            $addTelefone($c['telefone'], $rotulo, false);
        }

        return [
            'name'   => trim((string) $pessoa['nome']),
            'emails' => array_values($emails),
            'phones' => array_values($telefones),
        ];
    }

    // =================================================================
    // Envio
    // =================================================================

    /**
     * Envia uma pessoa (cadastro salvo ou excluido) depois do commit do cadastro. Nunca lanca excecao; grava o resultado
     * em apmail_contato_log e o devolve (situacao, operacao, mensagem).
     */
    public static function sincronizarPessoa(int $pessoa_id, string $origem = ApmailContatoLog::ORIGEM_CADASTRO): object
    {
        try
        {
            TTransaction::open(self::$database);
            $desligada = self::desligada();
            if ($desligada !== null)
            {
                $r = self::resultado(ApmailContatoLog::SITUACAO_IGNORADO, ApmailContatoLog::OPERACAO_NENHUMA, $desligada);
                self::registrar($pessoa_id, $origem, $r);
                TTransaction::close();
                return $r;
            }
            [$url, $token] = self::conexao();
            $contato = self::montarContato($pessoa_id);
            $enviar = $contato !== null && self::elegivel($pessoa_id);
            if (!$enviar && !self::jaEnviada($pessoa_id))
            {
                $r = self::resultado(ApmailContatoLog::SITUACAO_IGNORADO, ApmailContatoLog::OPERACAO_NENHUMA,
                    $contato === null ? 'Pessoa não encontrada.' : 'Fora dos grupos enviados ao APMail.');
                self::registrar($pessoa_id, $origem, $r);
                TTransaction::close();
                return $r;
            }
            TTransaction::close();

            $resposta = $enviar
                ? self::chamar('PUT', $url . self::ROTA . '/' . $pessoa_id, $token, $contato + ['source_label' => self::ROTULO])
                : self::chamar('DELETE', $url . self::ROTA . '/' . $pessoa_id, $token, null);
            $r = self::classificar($resposta, $enviar ? null : ($contato === null ? 'Pessoa excluída na Curciol: o contato continua no APMail, sem vínculo.' : 'Pessoa fora dos grupos enviados: o contato continua no APMail, sem vínculo.'));

            TTransaction::open(self::$database);
            self::registrar($pessoa_id, $origem, $r);
            TTransaction::close();
            return $r;
        }
        catch (Throwable $e)
        {
            TTransaction::rollbackAll();
            $r = self::resultado(ApmailContatoLog::SITUACAO_ERRO, ApmailContatoLog::OPERACAO_NENHUMA, 'Falha ao enviar ao APMail: ' . $e->getMessage());
            try
            {
                TTransaction::open(self::$database);
                self::registrar($pessoa_id, $origem, $r);
                TTransaction::close();
            }
            catch (Throwable $e2)
            {
                TTransaction::rollbackAll();
            }
            return $r;
        }
    }

    /** Exclusao da pessoa (depois do commit): desvincula no APMail; o contato continua la. */
    public static function aposExcluirPessoa(int $pessoa_id): object
    {
        return self::sincronizarPessoa($pessoa_id, ApmailContatoLog::ORIGEM_EXCLUSAO);
    }

    /**
     * "Sincronizar todos": envia as pessoas em chamadas de ate 50. Nunca lanca excecao por pessoa.
     *
     * @return array [situacao|operacao => quantidade]
     */
    public static function sincronizarLote(array $ids, string $origem = ApmailContatoLog::ORIGEM_LOTE): array
    {
        $contagem = [];
        $conta = function (object $r) use (&$contagem) {
            $chave = $r->situacao . '|' . $r->operacao;
            $contagem[$chave] = ($contagem[$chave] ?? 0) + 1;
        };
        TTransaction::open(self::$database);
        try
        {
            $desligada = self::desligada();
            if ($desligada !== null)
            {
                $r = self::resultado(ApmailContatoLog::SITUACAO_IGNORADO, ApmailContatoLog::OPERACAO_NENHUMA, $desligada);
                foreach ($ids as $id) { self::registrar((int) $id, $origem, $r); $conta($r); }
                TTransaction::close();
                return $contagem;
            }
            [$url, $token] = self::conexao();
            $itens = [];
            foreach ($ids as $id)
            {
                $id = (int) $id;
                $contato = self::montarContato($id);
                if ($contato !== null && self::elegivel($id))
                {
                    $itens[$id] = ['external_id' => (string) $id] + $contato;
                }
                elseif (self::jaEnviada($id))
                {
                    $itens[$id] = ['external_id' => (string) $id, 'deleted' => true];
                }
                else
                {
                    $r = self::resultado(ApmailContatoLog::SITUACAO_IGNORADO, ApmailContatoLog::OPERACAO_NENHUMA, 'Fora dos grupos enviados ao APMail.');
                    self::registrar($id, $origem, $r);
                    $conta($r);
                }
            }
            TTransaction::close();
        }
        catch (Throwable $e)
        {
            TTransaction::rollbackAll();
            throw $e;
        }

        foreach (array_chunk($itens, self::TAMANHO_LOTE_API, true) as $parte)
        {
            $resposta = self::chamar('POST', $url . self::ROTA, $token, ['source_label' => self::ROTULO, 'items' => array_values($parte)]);
            $json = json_decode((string) $resposta['corpo'], true);
            $porId = [];
            if ($resposta['status'] === 200 && is_array($json['data']['items'] ?? null))
            {
                foreach ($json['data']['items'] as $item) { $porId[(string) ($item['externalId'] ?? '')] = $item; }
            }
            TTransaction::open(self::$database);
            foreach ($parte as $id => $item)
            {
                $r = isset($porId[(string) $id])
                    ? self::deItem($porId[(string) $id], !empty($item['deleted']) ? 'Pessoa fora dos grupos enviados: o contato continua no APMail, sem vínculo.' : null)
                    : self::classificar($resposta['status'] === 200 ? ['status' => 502, 'corpo' => '', 'erro' => 'Resposta do APMail sem esta pessoa.'] : $resposta);
                $r->http_status = $resposta['status'];
                self::registrar($id, $origem, $r);
                $conta($r);
            }
            TTransaction::close();
        }
        return $contagem;
    }

    /** Ids do "Sincronizar todos": as pessoas da tela (grupos enviados e as ja enviadas), em ordem. */
    public static function idsDaTela(): array
    {
        TTransaction::open(self::$database);
        try
        {
            $ids = array_map('intval', TTransaction::get()->query('SELECT id FROM apmail_contato_view ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            TTransaction::close();
            return $ids;
        }
        catch (Throwable $e)
        {
            TTransaction::rollbackAll();
            throw $e;
        }
    }

    /** Como o contato esta no APMail agora (lupa da tela). */
    public static function consultar(int $pessoa_id): object
    {
        TTransaction::open(self::$database);
        [$url, $token] = self::conexao();
        TTransaction::close();
        if ($token === '')
        {
            return (object) ['ok' => false, 'mensagem' => 'Integração com o APMail desligada (escritório sem token).'];
        }
        $resposta = self::chamar('GET', $url . self::ROTA . '/' . $pessoa_id, $token, null);
        $json = json_decode((string) $resposta['corpo'], true);
        if ($resposta['status'] === 200 && is_array($json['data'] ?? null))
        {
            return (object) ['ok' => true, 'dados' => $json['data']];
        }
        return (object) ['ok' => false, 'mensagem' => self::classificar($resposta)->mensagem];
    }

    // =================================================================
    // Resultado e log
    // =================================================================

    private static function resultado(string $situacao, string $operacao, string $mensagem, array $extra = []): object
    {
        return (object) ($extra + ['situacao' => $situacao, 'operacao' => $operacao, 'mensagem' => $mensagem,
                                   'contato_id' => null, 'emails' => null, 'conflitos' => null, 'http_status' => null]);
    }

    /** Resposta de um PUT/DELETE. */
    private static function classificar(array $resposta, ?string $mensagemDesvinculo = null): object
    {
        $json = json_decode((string) $resposta['corpo'], true);
        if ($resposta['status'] === 200 && is_array($json['data'] ?? null))
        {
            $r = self::deItem($json['data'], $mensagemDesvinculo);
            $r->http_status = 200;
            return $r;
        }
        $status = (int) $resposta['status'];
        $motivo = trim((string) ($json['error']['message'] ?? ''));
        $textos = [
            0   => 'O APMail não respondeu' . ($resposta['erro'] ? ' (' . $resposta['erro'] . ')' : '') . '.',
            401 => 'Token do APMail inválido, vencido ou revogado.',
            403 => 'O token do APMail não tem a permissão "Sincronizar contatos" (contacts:write).',
            429 => 'O APMail pediu para aguardar (limite de chamadas).',
        ];
        $mensagem = $textos[$status] ?? ('O APMail recusou o envio (HTTP ' . $status . ')' . ($motivo !== '' ? ': ' . $motivo : '.'));
        return self::resultado(ApmailContatoLog::SITUACAO_ERRO, ApmailContatoLog::OPERACAO_NENHUMA, $mensagem, ['http_status' => $status]);
    }

    /** Um item da resposta do APMail (PUT, DELETE ou do lote). */
    private static function deItem(array $item, ?string $mensagemDesvinculo = null): object
    {
        $operacoes = [
            'created'   => ApmailContatoLog::OPERACAO_CRIADO,
            'updated'   => ApmailContatoLog::OPERACAO_ATUALIZADO,
            'linked'    => ApmailContatoLog::OPERACAO_VINCULADO,
            'unchanged' => ApmailContatoLog::OPERACAO_IGUAL,
            'unlinked'  => ApmailContatoLog::OPERACAO_DESVINCULADO,
        ];
        $status = (string) ($item['status'] ?? '');
        $conflitos = array_values(array_map(function ($c) { return ($c['email'] ?? '') . ': ' . ($c['reason'] ?? ''); }, (array) ($item['conflicts'] ?? [])));
        $ignorados = array_values(array_map(function ($i) { return ($i['value'] ?? '') . ' (' . ($i['reason'] ?? '') . ')'; }, (array) ($item['ignored'] ?? [])));
        $extra = ['contato_id' => $item['contactId'] ?? null, 'conflitos' => $conflitos ? implode("\n", $conflitos) : null];

        if ($status === 'error')
        {
            return self::resultado(ApmailContatoLog::SITUACAO_ERRO, ApmailContatoLog::OPERACAO_NENHUMA, (string) ($item['message'] ?? 'Falha no APMail.'), $extra);
        }
        if ($status === 'skipped' || $status === 'not_found')
        {
            $mensagem = $status === 'not_found'
                ? 'Não estava no APMail: nada a desvincular.'
                : ((string) ($item['message'] ?? '') ?: 'Nada enviado.');
            if ($conflitos) { $mensagem .= ' Conflitos: ' . implode('; ', $conflitos); }
            return self::resultado(ApmailContatoLog::SITUACAO_IGNORADO, ApmailContatoLog::OPERACAO_NENHUMA, $mensagem, $extra);
        }
        if (!isset($operacoes[$status]))
        {
            return self::resultado(ApmailContatoLog::SITUACAO_ERRO, ApmailContatoLog::OPERACAO_NENHUMA, 'Resposta inesperada do APMail.', $extra);
        }
        $textos = [
            'created'   => 'Contato criado no APMail.',
            'updated'   => 'Contato atualizado no APMail.',
            'linked'    => 'Vinculado ao contato que já existia no APMail com o mesmo e-mail.',
            'unchanged' => 'Já estava igual no APMail.',
            'unlinked'  => $mensagemDesvinculo ?? ('Desvinculado' . (!empty($item['message']) ? ' (' . rtrim((string) $item['message'], '.') . ')' : '') . ': o contato continua no APMail.'),
        ];
        $mensagem = $textos[$status];
        $avisos = [];
        if ($conflitos) { $avisos[] = 'E-mail em outro contato do APMail (não enviado): ' . implode('; ', $conflitos); }
        if ($ignorados) { $avisos[] = 'Ignorado por ser inválido: ' . implode('; ', $ignorados); }
        $situacao = $avisos ? ApmailContatoLog::SITUACAO_AVISO : ApmailContatoLog::SITUACAO_SUCESSO;
        return self::resultado($situacao, $operacoes[$status], trim($mensagem . ' ' . implode(' ', $avisos)), $extra);
    }

    /** Grava o resultado no log. Usa a transacao aberta. */
    private static function registrar(int $pessoa_id, string $origem, object $r): void
    {
        $log = new ApmailContatoLog();
        $log->pessoa_id = $pessoa_id;
        $log->origem = $origem;
        $log->operacao = $r->operacao;
        $log->situacao = $r->situacao;
        // contato desvinculado continua no APMail, mas sai da tela quando a pessoa nao e mais enviada
        $log->apmail_contato_id = $r->operacao === ApmailContatoLog::OPERACAO_DESVINCULADO ? null : ($r->contato_id ?: self::ultimoContato($pessoa_id));
        $log->conflitos = $r->conflitos;
        $log->http_status = $r->http_status;
        $log->mensagem = mb_substr((string) $r->mensagem, 0, 4000);
        $log->usuario_id = TSession::getValue('userid') ?: null;
        $log->store();
    }

    /** Contato do APMail do ultimo envio que deu certo (null = nunca enviada ou ja desvinculada). Usa a transacao aberta. */
    private static function ultimoContato(int $pessoa_id): ?string
    {
        $st = TTransaction::get()->prepare("SELECT apmail_contato_id, operacao FROM apmail_contato_log
                                             WHERE pessoa_id = ? AND (apmail_contato_id IS NOT NULL OR operacao = ?) ORDER BY id DESC LIMIT 1");
        $st->execute([$pessoa_id, ApmailContatoLog::OPERACAO_DESVINCULADO]);
        $linha = $st->fetch(PDO::FETCH_ASSOC);
        return $linha && $linha['operacao'] !== ApmailContatoLog::OPERACAO_DESVINCULADO ? (string) $linha['apmail_contato_id'] : null;
    }

    private static function jaEnviada(int $pessoa_id): bool
    {
        return self::ultimoContato($pessoa_id) !== null;
    }

    /** Aviso para o toast do cadastro quando o envio falhou (null = nada a avisar). */
    public static function avisoDaTela(object $r, string $salvo = 'Cadastro salvo'): ?string
    {
        return $r->situacao === ApmailContatoLog::SITUACAO_ERRO
            ? $salvo . ', mas o contato não foi atualizado no APMail: ' . $r->mensagem . ' Use "Sincronizar todos" em Configurações › APMail › Integração contatos.'
            : null;
    }

    // =================================================================
    // HTTP
    // =================================================================

    private static function chamar(string $metodo, string $url, string $token, ?array $corpo): array
    {
        if (self::$transporte)
        {
            return call_user_func(self::$transporte, $metodo, $url, $token, $corpo);
        }
        $ch = curl_init($url);
        $cabecalhos = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        if ($corpo !== null) { $cabecalhos[] = 'Content-Type: application/json'; }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER     => $cabecalhos,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_CONEXAO,
            CURLOPT_TIMEOUT        => $metodo === 'POST' ? 60 : self::TIMEOUT_TOTAL,
        ]);
        if ($corpo !== null)
        {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo, JSON_UNESCAPED_UNICODE));
        }
        $texto = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro = (string) curl_error($ch);
        curl_close($ch);
        return ['status' => $texto === false ? 0 : $status, 'corpo' => $texto === false ? '' : (string) $texto, 'erro' => $erro];
    }
}
