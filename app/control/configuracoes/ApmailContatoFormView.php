<?php

/**
 * Visualizacao de uma pessoa na "Integracao Contatos APMail" (11/12/2026): os dados na Curciol, o que e enviado ao
 * APMail, o contato como esta hoje no APMail (consulta ao vivo, so leitura) e o historico de envios.
 */
class ApmailContatoFormView extends TWindow
{
    protected $form; // form
    private static $database = 'escritorio';
    private static $formName = 'formView_ApmailContato';

    public function __construct($param)
    {
        parent::__construct();
        parent::setSize(0.8, null);
        parent::setTitle("Contato APMail");
        parent::setProperty('class', 'window_modal');
        parent::setDialogClass('curciol-janela-rolavel');

        if(!empty($param['target_container']))
        {
            $this->adianti_target_container = $param['target_container'];
        }

        $this->form = new BootstrapFormBuilder(self::$formName);
        $this->form->setTagName('div');
        $this->form->setFormTitle("");

        try
        {
            TTransaction::open(self::$database);

            $pessoa = new Pessoa((int) ($param['key'] ?? 0));
            $enviado = ApmailContatoService::montarContato((int) $pessoa->id) ?? ['name' => '', 'emails' => [], 'phones' => []];
            $elegivel = ApmailContatoService::elegivel((int) $pessoa->id);

            $logs = ApmailContatoLog::where('pessoa_id', '=', (int) $pessoa->id)
                                    ->orderBy('id', 'desc')
                                    ->take(10)
                                    ->load();

            TTransaction::close();

            // --- Curciol
            $this->form->addContent([$this->titulo('Na Curciol')]);

            $row = $this->form->addFields(
                [new TLabel("Nome:", null, '12px', 'B', '100%'), new TTextDisplay($pessoa->nome, '', '12px', '')],
                [new TLabel("CPF ou CNPJ:", null, '12px', 'B', '100%'), new TTextDisplay($this->documento($pessoa->cpf_cnpj), '', '12px', '')]
            );
            $row->layout = ['col-sm-6', 'col-sm-6'];

            // --- Enviado
            $this->form->addContent([$this->titulo($elegivel ? 'Enviado ao APMail' : 'Não enviado: fora dos grupos enviados ao APMail')]);
            $linhas = [];
            foreach ($enviado['emails'] as $e)
            {
                $linhas[] = ['E-mail', $e['email'], $e['label'], $e['is_primary'] ? 'Sim' : ''];
            }
            foreach ($enviado['phones'] as $t)
            {
                $linhas[] = ['Telefone', $t['number'], $t['label'], $t['is_primary'] ? 'Sim' : ''];
            }
            $this->form->addContent([empty($linhas)
                ? $this->aviso('Nenhum e-mail ou telefone no cadastro.')
                : $this->tabela(['Tipo', 'Valor', 'Rótulo', 'Principal'], $linhas)]);

            // --- APMail agora
            $this->form->addContent([$this->titulo('No APMail agora')]);

            $consulta = ApmailContatoService::consultar((int) $pessoa->id);

            if ($consulta->ok && !empty($consulta->dados['linked']))
            {
                $d = $consulta->dados;
                $linhas = [['Nome', (string) ($d['name'] ?? ''), '']];
                foreach ((array) ($d['emails'] ?? []) as $e)
                {
                    $linhas[] = ['E-mail' . (!empty($e['is_primary']) ? ' (principal)' : ''), (string) ($e['email'] ?? ''),
                                 !empty($e['managed']) ? 'Vindo da Curciol' : 'Digitado no APMail'];
                }
                $linhas[] = ['Atualizado em', empty($d['syncedAt']) ? '' : date('d/m/Y H:i', strtotime($d['syncedAt'])), ''];
                $this->form->addContent([$this->tabela(['Campo', 'Valor', 'Origem'], $linhas)]);
            }
            else
            {
                $this->form->addContent([$this->aviso($consulta->ok ? 'Esta pessoa não está vinculada a um contato do APMail.' : $consulta->mensagem)]);
            }

            // --- Historico
            $this->form->addContent([$this->titulo('Últimos envios')]);

            $origens = [
                ApmailContatoLog::ORIGEM_CADASTRO => 'Cadastro',
                ApmailContatoLog::ORIGEM_EXCLUSAO => 'Exclusão',
                ApmailContatoLog::ORIGEM_LOTE     => 'Sincronizar todos',
                ApmailContatoLog::ORIGEM_TELA     => 'Vínculo de telefone',
            ];
            $linhas = [];

            foreach ($logs as $log)
            {
                $linhas[] = [
                    TDateTime::convertToMask($log->data_criacao, 'yyyy-mm-dd hh:ii:ss', 'dd/mm/yyyy hh:ii'),
                    $origens[$log->origem] ?? $log->origem,
                    $log->operacao,
                    ['html' => ApmailContatoList::seloSituacao($log->situacao)],
                    $log->mensagem,
                ];
            }

            $this->form->addContent([empty($linhas)
                ? $this->aviso('Nenhum envio registrado.')
                : $this->tabela(['Data', 'Origem', 'Operação', 'Situação', 'Detalhe'], $linhas)]);
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
            TTransaction::rollback();
        }

        parent::add($this->form);
    }

    public function onShow($param = null)
    {
    }

    private function titulo($texto)
    {
        $el = new TElement('h5');
        $el->style = 'margin:14px 0 6px 0; font-weight:600;';
        $el->add(htmlspecialchars($texto, ENT_QUOTES, 'UTF-8'));

        return $el;
    }

    private function aviso($texto)
    {
        $el = new TElement('div');
        $el->class = 'alert alert-secondary';
        $el->style = 'margin:0; padding:8px 12px; font-size:12px;';
        $el->add(htmlspecialchars((string) $texto, ENT_QUOTES, 'UTF-8'));

        return $el;
    }

    /**
     * @param string[] $cabecalho
     * @param array[]  $linhas celula texto, ou ['html' => ...] ja escapado
     */
    private function tabela(array $cabecalho, array $linhas)
    {
        $html = "<table class='table table-sm table-bordered' style='font-size:12px; margin:0;'><thead><tr>";

        foreach ($cabecalho as $titulo)
        {
            $html .= '<th>' . htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8') . '</th>';
        }

        $html .= '</tr></thead><tbody>';

        foreach ($linhas as $linha)
        {
            $html .= '<tr>';

            foreach ($linha as $celula)
            {
                $html .= '<td>' . (is_array($celula) ? $celula['html'] : htmlspecialchars((string) $celula, ENT_QUOTES, 'UTF-8')) . '</td>';
            }

            $html .= '</tr>';
        }

        $html .= '</tbody></table>';

        $el = new TElement('div');
        $el->class = 'table-responsive';
        $el->add($html);

        return $el;
    }

    private function documento($valor)
    {
        $valor = preg_replace('/\D/', '', (string) $valor);

        if (strlen($valor) === 11)
        {
            return preg_replace("/(\d{3})(\d{3})(\d{3})(\d{2})/", "\$1.\$2.\$3-\$4", $valor);
        }

        if (strlen($valor) === 14)
        {
            return preg_replace("/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/", "\$1.\$2.\$3/\$4-\$5", $valor);
        }

        return $valor !== '' ? $valor : '-';
    }
}
