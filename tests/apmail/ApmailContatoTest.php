<?php
// tests/apmail/ApmailContatoTest.php
// Contatos da Curciol no APMail (11/12/2026): o que vai (Dados cadastrais + aba Contatos, sem os do representante legal),
// envio no salvar (PUT), resultado no log (criado, vinculado, conflito, erro), fora dos grupos (nada ou desvincula),
// exclusao (DELETE), "Sincronizar todos" (POST em partes de 50) e integracao desligada fora da producao.
// NUNCA fala com o APMail de verdade: APMail falso em memoria. Escritorio e log isolados num schema temporario; as
// pessoas de teste sao apagadas no fim.
require __DIR__ . '/../bootstrap.php';
if (!class_exists('TApplication')) { class TApplication extends AdiantiCoreApplication {} }

const MARCA = 'TESTE APMAIL CONTATO';

// ---------- escritorio e log isolados (o servico abre as proprias transacoes) ----------
$original = TConnection::getDatabaseInfo('escritorio');
if ($original['name'] !== 'curciol_homologacao') { throw new LogicException('Teste exige o banco de homologacao.'); }
$admin = TConnection::openArray(array_merge($original, ['keep' => 0]));
$schema = 'teste_apmail_' . getmypid();
$admin->exec("CREATE SCHEMA {$schema}");
$admin->exec("CREATE TABLE {$schema}.escritorio (LIKE public.escritorio INCLUDING ALL)");
$admin->exec("INSERT INTO {$schema}.escritorio SELECT * FROM public.escritorio");
$admin->exec("UPDATE {$schema}.escritorio SET token_apmail = 'TOKEN-FALSO', url_apmail = 'http://apmail.falso.invalid', apmail_contatos_grupos = '2'");
$admin->exec("CREATE TABLE {$schema}.apmail_contato_log (LIKE public.apmail_contato_log INCLUDING ALL)");
$definicao = $admin->query("SELECT pg_get_viewdef('public.apmail_contato_view'::regclass)")->fetchColumn();
// a copia da view le o escritorio e o log do schema de teste
$admin->exec("SET search_path TO {$schema}, public");
$admin->exec("CREATE VIEW {$schema}.apmail_contato_view AS {$definicao}");
$admin->exec("SET search_path TO public");
$ids = [];
register_shutdown_function(function () use ($admin, $schema, $original, &$ids) {
    while (TTransaction::get()) { TTransaction::rollback(); }
    TConnection::setDatabaseInfo('escritorio', $original);
    if ($ids)
    {
        $lista = implode(',', array_map('intval', $ids));
        $admin->exec("DELETE FROM pessoa_contato WHERE pessoa_id IN ({$lista}) OR representante_id IN ({$lista})");
        $admin->exec("DELETE FROM pessoa_grupo WHERE pessoa_id IN ({$lista})");
        $admin->exec("DELETE FROM pessoa WHERE id IN ({$lista})");
    }
    $admin->exec("DROP SCHEMA {$schema} CASCADE");
});
TConnection::setDatabaseInfo('escritorio', array_merge($original, ['keep' => 0, 'opts' => "options='-c search_path={$schema},public'"]));
TSession::setValue('userid', 1);

function q(string $sql, array $args = []): array { TTransaction::open('escritorio'); $st = TTransaction::get()->prepare($sql); $st->execute($args); $r = $st->fetchAll(PDO::FETCH_ASSOC); TTransaction::close(); return $r; }
function x(string $sql, array $args = []): void { TTransaction::open('escritorio'); TTransaction::get()->prepare($sql)->execute($args); TTransaction::close(); }
function ultimoLog(int $id): array { return q('SELECT * FROM apmail_contato_log WHERE pessoa_id = ? ORDER BY id DESC LIMIT 1', [$id])[0] ?? []; }

$novaPessoa = function (string $nome, ?string $email, ?string $telefone, array $grupos = [2]) use (&$ids) {
    $id = (int) q("INSERT INTO pessoa (tipo_pessoa_id, nome, email, telefone) VALUES (1, ?, ?, ?) RETURNING id", [MARCA . ' ' . $nome, $email, $telefone])[0]['id'];
    foreach ($grupos as $g) { x('INSERT INTO pessoa_grupo (pessoa_id, grupo_id) VALUES (?, ?)', [$id, $g]); }
    $ids[] = $id;
    return $id;
};
$contato = function (int $pessoa, array $c) {
    x("INSERT INTO pessoa_contato (pessoa_id, descricao, nome, telefone, email, principal, representante_id) VALUES (?, ?, ?, ?, ?, ?, ?)",
      [$pessoa, $c['descricao'] ?? null, $c['nome'] ?? null, $c['telefone'] ?? null, $c['email'] ?? null, $c['principal'] ?? 'N', $c['representante_id'] ?? null]);
};

// ---------- APMail falso ----------
$apmail = ['chamadas' => [], 'responder' => null];
$ok = function (array $data) { return ['status' => 200, 'erro' => '', 'corpo' => json_encode(['success' => true, 'data' => $data])]; };
ApmailContatoService::usarTransporte(function ($metodo, $url, $token, $corpo) use (&$apmail, $ok) {
    $apmail['chamadas'][] = compact('metodo', 'url', 'token', 'corpo');
    if ($apmail['responder']) { return ($apmail['responder'])($metodo, $url, $corpo); }
    $id = (string) basename(parse_url($url, PHP_URL_PATH));
    if ($metodo === 'POST')
    {
        return $ok(['items' => array_map(function ($i) {
            return ['externalId' => $i['external_id'], 'status' => !empty($i['deleted']) ? 'unlinked' : 'created', 'contactId' => '00000000-0000-4000-8000-' . str_pad($i['external_id'], 12, '0', STR_PAD_LEFT), 'conflicts' => [], 'ignored' => []];
        }, $corpo['items'])]);
    }
    return $ok(['externalId' => $id, 'status' => $metodo === 'DELETE' ? 'unlinked' : 'created', 'contactId' => '11111111-1111-4111-8111-111111111111', 'conflicts' => [], 'ignored' => []]);
});

try
{
    // ---------- o que vai ----------
    $rep = $novaPessoa('REPRESENTANTE', 'rep@teste.local', null, [4]);
    $maria = $novaPessoa('MARIA', 'maria@teste.local', '19998765432');
    $contato($maria, ['descricao' => 'Financeiro', 'email' => 'Financeiro@Teste.local', 'telefone' => '1932345678']);
    $contato($maria, ['nome' => 'Filho', 'email' => 'maria@teste.local']);                  // repetido: vai uma vez
    $contato($maria, ['descricao' => 'Do representante', 'email' => 'rep@teste.local', 'representante_id' => $rep]);
    $contato($maria, ['descricao' => 'Fixo velho', 'telefone' => '123']);                   // invalido: nao vai
    TTransaction::open('escritorio');
    $enviado = ApmailContatoService::montarContato($maria);
    $elegivelRep = ApmailContatoService::elegivel($rep);
    TTransaction::close();
    igual('nome do cadastro', MARCA . ' MARIA', $enviado['name']);
    igual('e-mails: o dos Dados (principal) e o da aba, minusculo, sem repetir nem o do representante', [
        ['email' => 'maria@teste.local', 'label' => 'Principal', 'is_primary' => true],
        ['email' => 'financeiro@teste.local', 'label' => 'Financeiro', 'is_primary' => false],
    ], $enviado['emails']);
    igual('telefones validos com +55, o principal primeiro', ['+5519998765432', '+551932345678'], array_column($enviado['phones'], 'number'));
    ok('representante legal fora do grupo Cliente nao e elegivel', !$elegivelRep);

    // ---------- salvar: PUT ----------
    $r = ApmailContatoService::sincronizarPessoa($maria);
    $chamada = $apmail['chamadas'][0] ?? [];
    igual('PUT na rota da pessoa com o token do escritorio', ['PUT', 'http://apmail.falso.invalid/api/integrations/contacts/curciol/' . $maria, 'TOKEN-FALSO'], [$chamada['metodo'] ?? null, $chamada['url'] ?? null, $chamada['token'] ?? null]);
    igual('corpo com o rotulo Curciol', 'Curciol', $chamada['corpo']['source_label'] ?? null);
    igual('resultado criado', ['SUCESSO', 'CRIADO'], [$r->situacao, $r->operacao]);
    $log = ultimoLog($maria);
    igual('log com o contato do APMail', ['SUCESSO', 'CRIADO', '11111111-1111-4111-8111-111111111111', 'CADASTRO'], [$log['situacao'], $log['operacao'], $log['apmail_contato_id'], $log['origem']]);
    ok('sem aviso no cadastro quando deu certo', ApmailContatoService::avisoDaTela($r) === null);

    // ---------- vinculado e conflito ----------
    $apmail['responder'] = function ($metodo, $url, $corpo) use ($ok) {
        return $ok(['status' => 'linked', 'contactId' => '22222222-2222-4222-8222-222222222222',
                    'conflicts' => [['email' => 'financeiro@teste.local', 'contactId' => 'x', 'reason' => 'E-mail já pertence a outro contato do APMail.']],
                    'ignored' => []]);
    };
    $r = ApmailContatoService::sincronizarPessoa($maria);
    igual('vinculado com conflito = aviso', ['AVISO', 'VINCULADO'], [$r->situacao, $r->operacao]);
    ok('mensagem cita o e-mail em conflito', strpos($r->mensagem, 'financeiro@teste.local') !== false, $r->mensagem);
    igual('conflito gravado no log', 'financeiro@teste.local: E-mail já pertence a outro contato do APMail.', ultimoLog($maria)['conflitos']);

    // ---------- erro do APMail nao impede o cadastro, so avisa ----------
    $apmail['responder'] = function () { return ['status' => 403, 'erro' => '', 'corpo' => '{"error":{"code":"integration_route_forbidden"}}']; };
    $r = ApmailContatoService::sincronizarPessoa($maria);
    igual('403 = erro', 'ERRO', $r->situacao);
    ok('mensagem explica a permissao', strpos($r->mensagem, 'contacts:write') !== false, $r->mensagem);
    ok('aviso no cadastro', strpos((string) ApmailContatoService::avisoDaTela($r, 'Cliente salvo'), 'Cliente salvo, mas') === 0);
    igual('erro mantem o contato do ultimo envio no log', '22222222-2222-4222-8222-222222222222', ultimoLog($maria)['apmail_contato_id']);
    $apmail['responder'] = function () { return ['status' => 0, 'erro' => 'Connection timed out', 'corpo' => '']; };
    $r = ApmailContatoService::sincronizarPessoa($maria);
    ok('sem resposta = erro com o motivo', $r->situacao === 'ERRO' && strpos($r->mensagem, 'Connection timed out') !== false, $r->mensagem);
    $apmail['responder'] = null;

    // ---------- fora dos grupos ----------
    $apmail['chamadas'] = [];
    $fornecedor = $novaPessoa('FORNECEDOR', 'forn@teste.local', null, [3]);
    $r = ApmailContatoService::sincronizarPessoa($fornecedor);
    igual('nunca enviada e fora dos grupos: nada chamado', [0, 'IGNORADO'], [count($apmail['chamadas']), $r->situacao]);
    x('DELETE FROM pessoa_grupo WHERE pessoa_id = ?', [$maria]);
    $r = ApmailContatoService::sincronizarPessoa($maria);
    igual('saiu dos grupos depois de enviada: DELETE (desvincula)', ['DELETE', 'DESVINCULADO'], [$apmail['chamadas'][0]['metodo'] ?? null, $r->operacao]);
    igual('desvinculada some da tela', 0, count(q('SELECT 1 FROM apmail_contato_view WHERE id = ?', [$maria])));
    $apmail['chamadas'] = [];
    ApmailContatoService::sincronizarPessoa($maria);
    igual('ja desvinculada: nao chama de novo', 0, count($apmail['chamadas']));

    // ---------- grupos configuraveis ----------
    TTransaction::open('escritorio');
    ApmailContatoService::salvarGrupos([2, 3, '3']);
    $grupos = ApmailContatoService::grupos();
    TTransaction::close();
    igual('grupos gravados sem repetir', [2, 3], $grupos);
    lanca('ao menos um grupo', function () { TTransaction::open('escritorio'); try { ApmailContatoService::salvarGrupos([]); } finally { TTransaction::rollback(); } }, 'ao menos um grupo');
    $r = ApmailContatoService::sincronizarPessoa($fornecedor);
    igual('fornecedor entra com o grupo novo', 'PUT', $apmail['chamadas'][0]['metodo'] ?? null);

    // ---------- exclusao ----------
    $apmail['chamadas'] = [];
    x('DELETE FROM pessoa_grupo WHERE pessoa_id = ?', [$fornecedor]);
    x('DELETE FROM pessoa WHERE id = ?', [$fornecedor]);
    $r = ApmailContatoService::aposExcluirPessoa($fornecedor);
    igual('excluida: DELETE com origem exclusao', ['DELETE', 'DESVINCULADO', 'EXCLUSAO'], [$apmail['chamadas'][0]['metodo'] ?? null, $r->operacao, ultimoLog($fornecedor)['origem'] ?? null]);

    // ---------- Sincronizar todos ----------
    $apmail['chamadas'] = [];
    $lote = [];
    for ($i = 1; $i <= 55; $i++) { $lote[] = $novaPessoa('LOTE ' . $i, "lote{$i}@teste.local", null); }
    $semEmail = $novaPessoa('SEM EMAIL', null, '11987654321');
    $contagem = ApmailContatoService::sincronizarLote(array_merge($lote, [$semEmail, $maria]));
    igual('duas chamadas POST (50 + resto)', ['POST', 'POST'], array_column($apmail['chamadas'], 'metodo'));
    igual('primeira parte com 50 itens', 50, count($apmail['chamadas'][0]['corpo']['items']));
    igual('pessoa sem e-mail vai assim mesmo (o APMail decide e devolve o motivo)', true, in_array((string) $semEmail, array_column($apmail['chamadas'][1]['corpo']['items'], 'external_id'), true));
    igual('maria (fora dos grupos, ja desvinculada) nao vai', ['IGNORADO|NENHUMA' => 1, 'SUCESSO|CRIADO' => 56], $contagem);
    igual('log de cada pessoa do lote', 'SINCRONIZAR_TODOS', ultimoLog($lote[54])['origem']);
    ok('ids da tela incluem o lote', count(array_intersect($lote, ApmailContatoService::idsDaTela())) === 55);

    // ---------- fora da producao, sem transporte: desligada ----------
    ApmailContatoService::usarTransporte(null);
    $r = ApmailContatoService::sincronizarPessoa($lote[0]);
    ok('homologacao nunca grava no APMail', $r->situacao === 'IGNORADO' && strpos($r->mensagem, 'homologação') !== false, $r->mensagem);
}
catch (Throwable $e)
{
    ok('sem excecao', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

fim();
