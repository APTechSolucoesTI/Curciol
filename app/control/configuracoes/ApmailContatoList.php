<?php

/**
 * Integracao Contatos APMail (Configuracoes > APMail), 11/12/2026.
 *
 * As pessoas dos grupos enviados ao APMail (apmail_contato_view) com o resultado do ultimo envio, a escolha dos grupos
 * e o "Sincronizar todos", que aplica a cada uma a mesma regra do salvamento do cadastro (ApmailContatoService). Roda
 * em lotes - uma requisicao por lote - para nao esbarrar no tempo maximo de uma requisicao. Mesma estrutura da
 * Integracao Contatos APChat.
 */
class ApmailContatoList extends TPage
{
    private $form; // form
    private $datagrid; // listing
    private $pageNavigation;
    private $loaded;
    private $filter_criteria;
    private static $database = 'escritorio';
    private static $activeRecord = 'ApmailContatoView';
    private static $primaryKey = 'id';
    private static $formName = 'formList_ApmailContatoView';
    private $showMethods = ['onReload', 'onSearch', 'onRefresh', 'onClearFilters', 'onGlobalSearch'];
    private $limit = 20;

    // pessoas por pedido (duas chamadas de 50 ao APMail): o painel de progresso anda a cada poucos segundos
    const TAMANHO_LOTE = 100;

    use BuilderDatagridTrait;

    /**
     * Class constructor
     * Creates the page, the form and the listing
     */
    public function __construct($param = null)
    {
        parent::__construct();

        if(!empty($param['target_container']))
        {
            $this->adianti_target_container = $param['target_container'];
        }

        // creates the form
        $this->form = new BootstrapFormBuilder(self::$formName);

        // define the form title
        $this->form->setFormTitle("Integração Contatos APMail");
        $this->limit = 20;

        $nome = new TEntry('nome');
        $cpf_cnpj = new TEntry('cpf_cnpj');
        $telefone = new TEntry('telefone');
        $email = new TEntry('email');
        $situacao = new TCombo('situacao');
        $nome_col = new TEntry('nome_col');
        $cpf_cnpj_col = new TEntry('cpf_cnpj_col');
        $telefone_col = new TEntry('telefone_col');
        $email_col = new TEntry('email_col');
        $situacao_col = new TCombo('situacao_col');
        $global_filter = new TEntry('global_filter');

        $situacao->addItems(self::situacoes());
        $situacao_col->addItems(self::situacoes());

        $nome_col->exitOnEnter();
        $cpf_cnpj_col->exitOnEnter();
        $telefone_col->exitOnEnter();
        $email_col->exitOnEnter();

        $global_filter->setEnterAction(new TAction([$this, 'onGlobalSearch']));

        $nome_col->setExitAction(new TAction([$this, 'onSearch'], ['static'=>'1']));
        $cpf_cnpj_col->setExitAction(new TAction([$this, 'onSearch'], ['static'=>'1']));
        $telefone_col->setExitAction(new TAction([$this, 'onSearch'], ['static'=>'1']));
        $email_col->setExitAction(new TAction([$this, 'onSearch'], ['static'=>'1']));

        $situacao_col->setChangeAction(new TAction([$this, 'onSearch'], ['static'=>'1']));

        $cpf_cnpj->setMaxLength(18);
        $email->forceLowerCase();
        $global_filter->setInnerIcon(new TImage('fas:search #9E9E9E'), 'left');

        $nome->forceUpperCase();
        $nome_col->forceUpperCase();
        $global_filter->forceUpperCase();

        $nome->setSize('100%');
        $email->setSize('100%');
        $cpf_cnpj->setSize('100%');
        $telefone->setSize('100%');
        $situacao->setSize('100%');
        $nome_col->setSize('100%');
        $email_col->setSize('100%');
        $global_filter->setSize(200);
        $cpf_cnpj_col->setSize('100%');
        $telefone_col->setSize('100%');
        $situacao_col->setSize('100%');

        $row1 = $this->form->addFields([new TLabel("Nome:", null, '14px', null, '100%'),$nome],[new TLabel("Situação no APMail:", null, '14px', null),$situacao]);
        $row1->layout = [' col-sm-7',' col-sm-5'];

        $row2 = $this->form->addFields([new TLabel("Documento (CPF ou CNPJ):", null, '14px', null),$cpf_cnpj],[new TLabel("Email:", null, '14px', null),$email],[new TLabel("Telefone:", null, '14px', null, '100%'),$telefone]);
        $row2->layout = [' col-sm-4',' col-sm-4',' col-sm-4'];

        // keep the form filled during navigation with session data
        $this->form->setData( TSession::getValue(__CLASS__.'_filter_data') );

        $btn_onsearch = $this->form->addAction("Buscar", new TAction([$this, 'onSearch']), 'fas:search #ffffff');
        $this->btn_onsearch = $btn_onsearch;
        $btn_onsearch->addStyleClass('btn-primary');

        // creates a Datagrid
        $this->datagrid = new TDataGrid;
        $this->datagrid->enableUserProperties('fa fa-cog', 'btn btn-default', new TAction([$this, 'setDatagridProperties']));
        $this->datagrid->setId(__CLASS__.'_datagrid');

        $this->datagrid_form = new TForm('datagrid_'.self::$formName);
        $this->datagrid_form->onsubmit = 'return false';

        $this->datagrid_form->addField($global_filter);
        $this->datagrid = new BootstrapDatagridWrapper($this->datagrid);
        $this->filter_criteria = new TCriteria;

        $this->datagrid->style = 'width: 100%';
        $this->datagrid->setHeight(400);

        $column_id = new TDataGridColumn('id', "Código", 'center' , '70px');
        $column_nome = new TDataGridColumn('nome', "Nome", 'left');
        $column_cpf_cnpj_transformed = new TDataGridColumn('cpf_cnpj', "CPF ou CNPJ", 'left');
        $column_telefone_transformed = new TDataGridColumn('telefone', "Telefone", 'left');
        $column_email = new TDataGridColumn('email', "Email", 'left');
        $column_situacao_transformed = new TDataGridColumn('situacao', "Situação no APMail", 'center');
        $column_grupos = new TDataGridColumn('grupos', "Grupos", 'left');
        $column_ultima_sincronizacao_transformed = new TDataGridColumn('ultima_sincronizacao', "Última sincronização", 'center');
        $column_mensagem_transformed = new TDataGridColumn('mensagem', "Detalhe", 'left');

        $column_cpf_cnpj_transformed->setTransformer(function($value, $object, $row, $cell = null, $last_row = null)
        {
            if(strlen((string) $value)==11){
                return preg_replace("/(\d{3})(\d{3})(\d{3})(\d{2})/", "\$1.\$2.\$3-\$4", $value);
            }

            return preg_replace("/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/", "\$1.\$2.\$3/\$4-\$5", (string) $value);

        });

        $column_telefone_transformed->setTransformer(function($value, $object, $row, $cell = null, $last_row = null)
        {
            if($value!=NULL && $value!="" && isset($value) && !empty($value)){
                return "(".substr($value,0,2).") ".substr($value,2,-4)."-".substr($value,-4);
            }
        });

        $column_situacao_transformed->setTransformer(function($value, $object, $row, $cell = null, $last_row = null)
        {
            return self::seloSituacao($value);
        });

        $column_ultima_sincronizacao_transformed->setTransformer(function($value, $object, $row, $cell = null, $last_row = null)
        {
            return empty($value) ? '-' : TDateTime::convertToMask($value, 'yyyy-mm-dd hh:ii:ss', 'dd/mm/yyyy hh:ii');
        });

        $column_mensagem_transformed->setTransformer(function($value, $object, $row, $cell = null, $last_row = null)
        {
            $texto = trim((string) $value);

            if ($texto === '')
            {
                return '';
            }

            $curto = mb_strlen($texto) > 70 ? mb_substr($texto, 0, 70) . '…' : $texto;

            return "<span title='" . htmlspecialchars($texto, ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars($curto, ENT_QUOTES, 'UTF-8') . "</span>";
        });

        $order_id = new TAction(array($this, 'onReload'));
        $order_id->setParameter('order', 'id');
        $column_id->setAction($order_id);
        $order_nome = new TAction(array($this, 'onReload'));
        $order_nome->setParameter('order', 'nome');
        $column_nome->setAction($order_nome);
        $order_cpf_cnpj_transformed = new TAction(array($this, 'onReload'));
        $order_cpf_cnpj_transformed->setParameter('order', 'cpf_cnpj');
        $column_cpf_cnpj_transformed->setAction($order_cpf_cnpj_transformed);
        $order_telefone_transformed = new TAction(array($this, 'onReload'));
        $order_telefone_transformed->setParameter('order', 'telefone');
        $column_telefone_transformed->setAction($order_telefone_transformed);
        $order_email = new TAction(array($this, 'onReload'));
        $order_email->setParameter('order', 'email');
        $column_email->setAction($order_email);
        $order_situacao = new TAction(array($this, 'onReload'));
        $order_situacao->setParameter('order', 'situacao');
        $column_situacao_transformed->setAction($order_situacao);
        $order_ultima = new TAction(array($this, 'onReload'));
        $order_ultima->setParameter('order', 'ultima_sincronizacao');
        $column_ultima_sincronizacao_transformed->setAction($order_ultima);

        $this->datagrid->addColumn($column_id);
        $this->datagrid->addColumn($column_nome);
        $this->datagrid->addColumn($column_cpf_cnpj_transformed);
        $this->datagrid->addColumn($column_telefone_transformed);
        $this->datagrid->addColumn($column_email);
        $this->datagrid->addColumn($column_grupos);
        $this->datagrid->addColumn($column_situacao_transformed);
        $this->datagrid->addColumn($column_ultima_sincronizacao_transformed);
        $this->datagrid->addColumn($column_mensagem_transformed);

        $action_onShow = new TDataGridAction(array('ApmailContatoFormView', 'onShow'));
        $action_onShow->setUseButton(false);
        $action_onShow->setButtonClass('btn btn-default btn-sm');
        $action_onShow->setLabel("Visualizar");
        $action_onShow->setImage('fas:search #607D8B');
        $action_onShow->setField(self::$primaryKey);

        $this->datagrid->addAction($action_onShow);

        $this->applyDatagridProperties();
        // create the datagrid model
        $this->datagrid->createModel();

        $tr = new TElement('tr');
        $tr->id = 'datagrid-header-filter-row';
        $this->datagrid->prependRow($tr);

        if(!$action_onShow->isHidden())
        {
            $tr->add(TElement::tag('td', ''));
        }
        $td_empty = TElement::tag('td', "");
        $tr->add($td_empty);
        $tr->add(TElement::tag('td', $nome_col));
        $tr->add(TElement::tag('td', $cpf_cnpj_col));
        $tr->add(TElement::tag('td', $telefone_col));
        $tr->add(TElement::tag('td', $email_col));
        $tr->add(TElement::tag('td', ''));
        $tr->add(TElement::tag('td', $situacao_col));
        $tr->add(TElement::tag('td', ''));
        $tr->add(TElement::tag('td', ''));

        $this->datagrid_form->addField($nome_col);
        $this->datagrid_form->addField($cpf_cnpj_col);
        $this->datagrid_form->addField($telefone_col);
        $this->datagrid_form->addField($email_col);
        $this->datagrid_form->addField($situacao_col);

        $this->datagrid_form->setData( TSession::getValue(__CLASS__.'_filter_data') );

        // creates the page navigation
        $this->pageNavigation = new TPageNavigation;
        $this->pageNavigation->enableCounters();
        $this->pageNavigation->setAction(new TAction(array($this, 'onReload')));
        $this->pageNavigation->setWidth($this->datagrid->getWidth());

        $panel = new TPanelGroup("Integração Contatos APMail");
        $panel->datagrid = 'datagrid-container';
        $this->datagridPanel = $panel;

        // grupos enviados e integracao ligada/desligada
        try
        {
            TTransaction::open(self::$database);
            $grupos = ApmailContatoService::grupos();
            $nomes = Grupo::where('id', 'in', $grupos)->orderBy('nome')->getIndexedArray('id', 'nome');
            $desligada = ApmailContatoService::desligada();
            TTransaction::close();
            $aviso = new TElement('div');
            $aviso->class = 'alert ' . ($desligada ? 'alert-warning' : 'alert-info');
            $aviso->style = 'margin-bottom:8px; font-size:12px';
            $aviso->add('<b>Grupos enviados ao APMail:</b> ' . htmlspecialchars(implode(', ', $nomes) ?: '-')
                . '. Ao salvar uma pessoa desses grupos, o nome, os e-mails e os telefones vão na hora para o contato do APMail. '
                . 'Quem sai dos grupos ou é excluído fica desvinculado (o contato continua no APMail).'
                . ($desligada ? '<br><b>' . htmlspecialchars($desligada) . '</b>' : ''));
            $panel->add($aviso);
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
        }

        $panel->add($this->datagrid_form);

        $panel->getBody()->class .= ' table-responsive';

        $panel->addFooter($this->pageNavigation);

        $headerActions = new TElement('div');
        $headerActions->class = ' datagrid-header-actions ';
        $headerActions->style = 'justify-content: space-between;';

        $head_left_actions = new TElement('div');
        $head_left_actions->class = ' datagrid-header-actions-left-actions ';

        $head_right_actions = new TElement('div');
        $head_right_actions->class = ' datagrid-header-actions-left-actions ';

        $headerActions->add($head_left_actions);
        $headerActions->add($head_right_actions);

        $this->datagrid_form->add($headerActions);

        $button_buscar = new TButton('button_button_buscar');
        $button_buscar->setAction(new TAction(['ApmailContatoList', 'onGlobalSearch']), "Buscar");
        $button_buscar->addStyleClass('btn-default');
        $button_buscar->setImage('fas:search #9E9E9E');

        $this->datagrid_form->addField($button_buscar);

        $button_cadastrar = new TButton('button_button_cadastrar');
        $button_cadastrar->setAction(new TAction(['ClienteForm', 'onShow']), "Cadastrar");
        $button_cadastrar->addStyleClass('btn-default');
        $button_cadastrar->setImage('fas:plus #69aa46');

        $this->datagrid_form->addField($button_cadastrar);

        $button_filtros = new TButton('button_button_filtros');
        $button_filtros->setAction(new TAction(['ApmailContatoList', 'onShowCurtainFilters']), "Filtros");
        $button_filtros->addStyleClass('btn-default');
        $button_filtros->setImage('fas:filter #000000');

        $this->datagrid_form->addField($button_filtros);

        $button_atualizar = new TButton('button_button_atualizar');
        $button_atualizar->setAction(new TAction(['ApmailContatoList', 'onRefresh']), "Atualizar");
        $button_atualizar->addStyleClass('btn-default');
        $button_atualizar->setImage('fas:sync-alt #03a9f4');

        $this->datagrid_form->addField($button_atualizar);

        $button_limpar_filtros = new TButton('button_button_limpar_filtros');
        $button_limpar_filtros->setAction(new TAction(['ApmailContatoList', 'onClearFilters']), "Limpar filtros");
        $button_limpar_filtros->addStyleClass('btn-default');
        $button_limpar_filtros->setImage('fas:eraser #f44336');

        $this->datagrid_form->addField($button_limpar_filtros);

        $button_sincronizar = new TButton('button_button_sincronizar');
        $button_sincronizar->setAction(new TAction(['ApmailContatoList', 'onSincronizarTodos'], ['static' => 1]), "Sincronizar todos");
        $button_sincronizar->addStyleClass('btn-default');
        $button_sincronizar->setImage('fas:envelope #13799C');

        $button_grupos = new TButton('button_button_grupos');
        $button_grupos->setAction(new TAction(['ApmailContatoList', 'onGrupos'], ['static' => 1]), "Grupos enviados");
        $button_grupos->addStyleClass('btn-default');
        $button_grupos->setImage('fas:users-cog #607D8B');

        $this->datagrid_form->addField($button_grupos);

        $this->datagrid_form->addField($button_sincronizar);

        $dropdown_button_exportar = new TDropDown("Exportar", 'fas:file-export #2d3436');
        $dropdown_button_exportar->setPullSide('right');
        $dropdown_button_exportar->setButtonClass('btn btn-default waves-effect dropdown-toggle');
        $dropdown_button_exportar->addPostAction( "CSV", new TAction(['ApmailContatoList', 'onExportCsv'],['static' => 1]), 'datagrid_'.self::$formName, 'fas:table #00b894' );
        $dropdown_button_exportar->addPostAction( "PDF", new TAction(['ApmailContatoList', 'onExportPdf'],['static' => 1]), 'datagrid_'.self::$formName, 'far:file-pdf #e74c3c' );
        $dropdown_button_exportar->addPostAction( "XLS", new TAction(['ApmailContatoList', 'onExportXls']), 'datagrid_'.self::$formName, 'fas:file-excel #4CAF50' );

        $head_left_actions->add($button_cadastrar);
        $head_left_actions->add($button_filtros);
        $head_left_actions->add($button_atualizar);
        $head_left_actions->add($button_limpar_filtros);
        $head_left_actions->add($dropdown_button_exportar);
        $head_left_actions->add($button_sincronizar);
        $head_left_actions->add($button_grupos);

        $head_right_actions->add($global_filter);
        $head_right_actions->add($button_buscar);

        $this->datagrid_form->add($this->datagrid);

        $this->button_filtros = $button_filtros;

        // vertical box container
        $container = new TVBox;
        $container->style = 'width: 100%';
        if(empty($param['target_container']))
        {
            $container->add(TBreadCrumb::create(["Configurações", "APMail", "Integração contatos"]));
        }

        $container->add($panel);

        parent::add($container);

    }

    /**
     * Situacoes possiveis do ultimo envio. NUNCA = pessoa que ainda nao passou pelo envio (sem linha no log).
     */
    private static function situacoes(): array
    {
        return [
            'NUNCA'    => 'Nunca sincronizado',
            'SUCESSO'  => 'Sincronizado',
            'AVISO'    => 'Sincronizado com aviso',
            'ERRO'     => 'Erro',
            'IGNORADO' => 'Não enviado',
        ];
    }

    public static function seloSituacao($situacao): string
    {
        $cores = [
            'SUCESSO'  => '#2e7d32',
            'AVISO'    => '#ef6c00',
            'ERRO'     => '#c62828',
            'IGNORADO' => '#607d8b',
        ];

        $chave = empty($situacao) ? 'NUNCA' : (string) $situacao;
        $rotulo = self::situacoes()[$chave] ?? $chave;
        $cor = $cores[$chave] ?? '#90a4ae';

        return "<span class='label' style='background:{$cor}; color:#fff; padding:3px 8px; border-radius:10px; font-size:11px; white-space:nowrap;'>"
             . htmlspecialchars($rotulo, ENT_QUOTES, 'UTF-8') . "</span>";
    }

    // =================================================================
    // Grupos enviados
    // =================================================================

    public static function onGrupos($param = null)
    {
        try
        {
            TTransaction::open(self::$database);
            $todos = Grupo::orderBy('nome')->getIndexedArray('id', 'nome');
            $marcados = ApmailContatoService::grupos();
            TTransaction::close();

            $form = new BootstrapFormBuilder('form_apmail_grupos');
            $grupos = new TCheckGroup('grupos');
            $grupos->addItems($todos);
            $grupos->setLayout('vertical');
            $grupos->setValue($marcados);
            $form->addFields([new TLabel('Pessoas destes grupos viram contatos no APMail:', null, '14px', 'B', '100%'), $grupos]);
            $form->addContent([new TLabel('<small>Quem sai dos grupos fica desvinculado no APMail no próximo salvamento ou no "Sincronizar todos" (o contato continua lá, editável).</small>', '#777', '12px')]);
            $botao = $form->addAction('Salvar', new TAction([__CLASS__, 'onSalvarGrupos'], ['static' => 1]), 'fas:save #ffffff');
            $botao->addStyleClass('btn-primary');

            $janela = TWindow::create('Grupos enviados ao APMail', 0.4, null);
            $janela->add($form);
            $janela->show();
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    public static function onSalvarGrupos($param = null)
    {
        try
        {
            TTransaction::open(self::$database);
            ApmailContatoService::salvarGrupos((array) ($param['grupos'] ?? []));
            TTransaction::close();
            TWindow::closeWindow();
            TToast::show('success', 'Grupos salvos. Use "Sincronizar todos" para enviar quem entrou e desvincular quem saiu.', 'topRight', 'far:check-circle');
            AdiantiCoreApplication::loadPage(__CLASS__, 'onReload');
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    // =================================================================
    // Sincronizar todos
    // =================================================================

    public static function onSincronizarTodos($param = null)
    {
        try
        {
            TTransaction::open(self::$database);
            $desligada = ApmailContatoService::desligada();
            TTransaction::close();
            if ($desligada !== null)
            {
                new TMessage('info', $desligada);
                return;
            }

            $total = count(ApmailContatoService::idsDaTela());

            if ($total === 0)
            {
                new TMessage('info', 'Nenhuma pessoa nos grupos enviados ao APMail.');
                return;
            }

            // uma sincronizacao interrompida (aba recarregada ou fechada): continua de onde parou ou recomeca
            $parou = (int) TSession::getValue(__CLASS__ . '_parou');
            if ($parou > 0 && $parou < $total)
            {
                new TQuestion(
                    "Uma sincronização foi interrompida em {$parou} de {$total} pessoas.<br><br>"
                    . "Continuar de onde parou? (Recomeçar refaz desde o início; quem já está igual no APMail não muda.)<br><br>"
                    . "Enquanto roda, não recarregue nem navegue nesta aba: para usar o sistema, abra outra aba.",
                    new TAction([__CLASS__, 'onIniciarSincronizacao'], ['offset' => $parou, 'static' => 1]),
                    new TAction([__CLASS__, 'onIniciarSincronizacao'], ['offset' => 0, 'static' => 1]),
                    'Sincronizar todos', 'Continuar de onde parou', 'Recomeçar do início'
                );
                return;
            }

            new TQuestion(
                "Enviar ao APMail as {$total} pessoas desta lista?<br><br>"
                . "Cada pessoa vira (ou atualiza) um contato no APMail com o nome, os e-mails e os telefones do cadastro e da aba Contatos. "
                . "Um contato avulso que já exista no APMail com o mesmo e-mail é vinculado. Quem já está igual não muda; quem saiu dos grupos é desvinculado. "
                . "O processo roda em lotes de " . self::TAMANHO_LOTE . ".<br><br>"
                . "Enquanto roda, não recarregue nem navegue nesta aba: para usar o sistema, abra outra aba. Se for interrompido, é só clicar de novo para continuar de onde parou.",
                new TAction([__CLASS__, 'onIniciarSincronizacao'], ['offset' => 0, 'static' => 1])
            );
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    /**
     * Confirmado: mostra o painel de progresso na hora (0% ou de onde parou) e pede o primeiro lote.
     */
    public static function onIniciarSincronizacao($param = null)
    {
        $offset = max(0, (int) ($param['offset'] ?? 0));
        $total = count(ApmailContatoService::idsDaTela());
        TSession::setValue(__CLASS__ . '_inicio', microtime(true));
        TSession::setValue(__CLASS__ . '_inicio_feitos', $offset);
        if ($offset === 0) { TSession::setValue(__CLASS__ . '_lote', []); }
        self::painelProgresso($offset, $total, (array) TSession::getValue(__CLASS__ . '_lote'), false);
        TScript::create("Adianti.waitMessage = false; __adianti_ajax_exec('class=ApmailContatoList&method=onSincronizarLote&offset={$offset}');");
    }

    /**
     * Painel fixo no canto da tela com o andamento do "Sincronizar todos": quanto ja foi, quanto falta, tempo estimado e
     * o resultado ate agora. Atualizado a cada lote.
     */
    private static function painelProgresso(int $feitos, int $total, array $contagem, bool $fim): void
    {
        $n = function ($v) { return number_format((int) $v, 0, ',', '.'); };
        $tempo = function (float $s) {
            $s = (int) round($s);
            if ($s < 60) { return $s . ' s'; }
            $m = intdiv($s, 60);
            return $m < 60 ? $m . ' min ' . ($s % 60) . ' s' : intdiv($m, 60) . ' h ' . ($m % 60) . ' min';
        };
        $pct = $total > 0 ? (int) floor($feitos * 100 / $total) : 100;
        $decorrido = microtime(true) - (float) (TSession::getValue(__CLASS__ . '_inicio') ?: microtime(true));
        $feitosAgora = $feitos - (int) TSession::getValue(__CLASS__ . '_inicio_feitos');
        $falta = max(0, $total - $feitos);

        $soma = function (string $prefixo) use ($contagem) {
            $t = 0;
            foreach ($contagem as $chave => $q) { if (strpos($chave, $prefixo) === 0) { $t += $q; } }
            return $t;
        };
        $operacao = function (string $op) use ($contagem) {
            return ($contagem['SUCESSO|' . $op] ?? 0) + ($contagem['AVISO|' . $op] ?? 0);
        };
        $resultado = [
            ['Criados', $operacao(ApmailContatoLog::OPERACAO_CRIADO), '#2e7d32'],
            ['Vinculados a contato existente', $operacao(ApmailContatoLog::OPERACAO_VINCULADO), '#2e7d32'],
            ['Atualizados', $operacao(ApmailContatoLog::OPERACAO_ATUALIZADO), '#1565c0'],
            ['Já iguais', $operacao(ApmailContatoLog::OPERACAO_IGUAL), '#607d8b'],
            ['Desvinculados', $operacao(ApmailContatoLog::OPERACAO_DESVINCULADO), '#607d8b'],
            ['Com aviso (conflito de e-mail)', $soma('AVISO|'), '#ef6c00'],
            ['Não enviados (sem e-mail válido)', $soma('IGNORADO|'), '#607d8b'],
            ['Com erro', $soma('ERRO|'), '#c62828'],
        ];
        $linhas = '';
        foreach ($resultado as [$rotulo, $q, $cor])
        {
            $linhas .= '<div style="display:flex;justify-content:space-between"><span>' . $rotulo . '</span><b style="color:' . $cor . '">' . $n($q) . '</b></div>';
        }

        if ($fim)
        {
            $titulo = '<i class="fas fa-check-circle" style="color:#2e7d32"></i> Sincronização concluída';
            $previsao = 'Tempo total: ' . $tempo($decorrido);
            $rodape = '<button type="button" class="btn btn-sm btn-default" style="margin-top:8px;width:100%" onclick="document.getElementById(\'apmail-progresso\').remove()">Fechar</button>';
        }
        else
        {
            $titulo = '<i class="fas fa-sync fa-spin" style="color:#1565c0"></i> Sincronizando com o APMail';
            $previsao = 'Decorrido: ' . $tempo($decorrido) . ($feitosAgora > 0 ? ' · faltam cerca de ' . $tempo($decorrido / $feitosAgora * $falta) : ' · calculando o tempo...');
            $rodape = '<div style="margin-top:8px;color:#c62828;font-size:11px">Não recarregue nem navegue nesta aba. Para usar o sistema, abra outra aba.</div>';
        }

        $html = '<div style="font-weight:600;margin-bottom:6px">' . $titulo . '</div>'
              . '<div style="background:#e3e8ef;border-radius:6px;height:14px;overflow:hidden"><div style="background:' . ($fim ? '#2e7d32' : '#1565c0') . ';height:100%;width:' . $pct . '%;transition:width .4s"></div></div>'
              . '<div style="display:flex;justify-content:space-between;margin:4px 0 2px"><span><b>' . $n($feitos) . '</b> de ' . $n($total) . ' pessoas</span><b>' . $pct . '%</b></div>'
              . '<div style="color:#555;margin-bottom:6px">' . ($fim ? '' : 'Faltam <b>' . $n($falta) . '</b> · ') . $previsao . '</div>'
              . '<div style="border-top:1px solid #e3e8ef;padding-top:6px">' . $linhas . '</div>' . $rodape;

        TScript::create("(function () { var d = document.getElementById('apmail-progresso'); if (!d) { d = document.createElement('div'); d.id = 'apmail-progresso';"
            . " d.setAttribute('style', 'position:fixed;right:20px;bottom:20px;z-index:100000;width:340px;background:#fff;border:1px solid #c9d1dc;border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.2);padding:12px 14px;font-size:13px');"
            . " document.body.appendChild(d); } d.innerHTML = " . json_encode($html) . "; })();");
    }

    /**
     * Um lote. Ao terminar, agenda o proximo pelo navegador; no ultimo, mostra o resumo e recarrega a lista.
     */
    public static function onSincronizarLote($param = null)
    {
        try
        {
            set_time_limit(300);

            $offset = max(0, (int) ($param['offset'] ?? 0));
            $ids = ApmailContatoService::idsDaTela();
            $total = count($ids);

            $contagem = ($offset === 0) ? [] : (array) TSession::getValue(__CLASS__ . '_lote');
            foreach (ApmailContatoService::sincronizarLote(array_slice($ids, $offset, self::TAMANHO_LOTE), ApmailContatoLog::ORIGEM_LOTE) as $chave => $q)
            {
                $contagem[$chave] = ($contagem[$chave] ?? 0) + $q;
            }
            TSession::setValue(__CLASS__ . '_lote', $contagem);

            $feitos = min($total, $offset + self::TAMANHO_LOTE);
            // ponto onde esta: se a aba for recarregada ou fechada, o "Sincronizar todos" oferece continuar daqui
            TSession::setValue(__CLASS__ . '_parou', $feitos);

            if ($feitos < $total)
            {
                self::painelProgresso($feitos, $total, $contagem, false);
                TScript::create("Adianti.waitMessage = false; __adianti_ajax_exec('class=ApmailContatoList&method=onSincronizarLote&offset={$feitos}');");
                return;
            }

            self::painelProgresso($feitos, $total, $contagem, true);
            TSession::setValue(__CLASS__ . '_lote', null);
            TSession::setValue(__CLASS__ . '_parou', null);

            $erros = 0;
            foreach ($contagem as $chave => $q) { if (strpos($chave, 'ERRO|') === 0) { $erros += $q; } }
            new TMessage($erros ? 'warning' : 'info', "Sincronização concluída: {$total} pessoas."
                . ($erros ? "<br><br><b>{$erros}</b> com erro: confira a coluna \"Detalhe\" e clique de novo em \"Sincronizar todos\"." : '')
                . "<br><br>O detalhe de cada uma fica na coluna \"Detalhe\".");

            AdiantiCoreApplication::loadPage(__CLASS__, 'onReload');
        }
        catch (Exception $e)
        {
            TTransaction::rollbackAll();
            new TMessage('error', $e->getMessage());
        }
    }

    // =================================================================
    // Padrao das listagens
    // =================================================================

    public function onGlobalSearch($param = null)
    {
        $param['globalSearch'] = true;
        $this->onSearch($param);
    }

    public static function onShowCurtainFilters($param = null)
    {
        try
        {
            $object = new stdClass();
            $object->nome = null;
            $object->cpf_cnpj = null;
            $object->email = null;
            $object->telefone = null;
            $object->situacao = null;

            // a cortina mostra os filtros aplicados agora (eles se somam aos das colunas e dos botoes rapidos)
            $object = (object) array_merge((array) $object, (array) (TSession::getValue(__CLASS__.'_filter_data') ?: []));
            TForm::sendData(self::$formName, $object);

            $filter = new self([]);

            $btnClose = new TButton('closeCurtain');
            $btnClose->class = 'btn btn-sm btn-default';
            $btnClose->style = 'margin-right:10px;';
            $btnClose->onClick = "Template.closeRightPanel();";
            $btnClose->setLabel("Fechar");
            $btnClose->setImage('fas:times');

            $filter->form->addHeaderWidget($btnClose);

            $page = new TPage();
            $page->setTargetContainer('adianti_right_panel');
            $page->setProperty('page-name', 'ApmailContatoListSearch');
            $page->setProperty('page_name', 'ApmailContatoListSearch');
            $page->adianti_target_container = 'adianti_right_panel';
            $page->target_container = 'adianti_right_panel';
            $page->add($filter->form);
            $page->setIsWrapped(true);
            $page->show();
        }
        catch (Exception $e)
        {
            new TMessage('error', $e->getMessage());
        }
    }

    public function onRefresh($param = null)
    {
        $this->onReload([]);
    }

    public function onClearFilters($param = null)
    {
        TSession::setValue(__CLASS__.'_filter_data', NULL);
        TSession::setValue(__CLASS__.'_filters', NULL);

        // os formularios tambem (senao o cabecalho continuava mostrando os filtros antigos)
        if (!empty($this->form)) { $this->form->clear(); }
        if (!empty($this->datagrid_form)) { $this->datagrid_form->clear(); }

        $this->onReload(['offset' => 0, 'first_page' => 1]);
    }

    public function onExportCsv($param = null)
    {
        try
        {
            $output = 'app/output/'.uniqid().'.csv';

            if ( (!file_exists($output) && is_writable(dirname($output))) OR is_writable($output))
            {
                $this->limit = 0;
                $objects = $this->onReload();

                if ($objects)
                {
                    $handler = fopen($output, 'w');
                    TTransaction::open(self::$database);

                    fputcsv($handler, array_map(function ($column) { return $column->getLabel(); }, $this->datagrid->getColumns()));

                    foreach ($objects as $object)
                    {
                        fputcsv($handler, $this->linhaExportacao($object));
                    }

                    fclose($handler);
                    TTransaction::close();
                }
                else
                {
                    throw new Exception(_t('No records found'));
                }

                TPage::openFile($output);
            }
            else
            {
                throw new Exception(_t('Permission denied') . ': ' . $output);
            }
        }
        catch (Exception $e) // in case of exception
        {
            new TMessage('error', $e->getMessage()); // shows the exception error message
        }
    }

    public function onExportPdf($param = null)
    {
        try
        {
            $output = 'app/output/'.uniqid().'.pdf';

            if ( (!file_exists($output) && is_writable(dirname($output))) OR is_writable($output))
            {
                $this->limit = 0;
                $this->datagrid->prepareForPrinting();
                $this->onReload();

                $html = clone $this->datagrid;
                $contents = file_get_contents('app/resources/styles-print.html') . $html->getContents();

                $dompdf = new \Dompdf\Dompdf;
                $dompdf->loadHtml($contents);
                $dompdf->setPaper('A4', 'landscape');
                $dompdf->render();

                file_put_contents($output, $dompdf->output());

                $window = TWindow::create('PDF', 0.8, 0.8);
                $object = new TElement('object');
                $object->data  = $output;
                $object->type  = 'application/pdf';
                $object->style = "width: 100%; height:calc(100% - 10px)";

                $window->add($object);
                $window->show();
            }
            else
            {
                throw new Exception(_t('Permission denied') . ': ' . $output);
            }
        }
        catch (Exception $e) // in case of exception
        {
            new TMessage('error', $e->getMessage()); // shows the exception error message
        }
    }

    public function onExportXls($param = null)
    {
        try
        {
            $output = 'app/output/'.uniqid().'.xls';

            if ( (!file_exists($output) && is_writable(dirname($output))) OR is_writable($output))
            {
                $widths = [];
                $titles = [];

                foreach ($this->datagrid->getColumns() as $column)
                {
                    $titles[] = $column->getLabel();
                    $width    = 100;

                    if (is_null($column->getWidth()))
                    {
                        $width = 100;
                    }
                    else if (strpos((string)$column->getWidth(), '%') !== false)
                    {
                        $width = ((int) $column->getWidth()) * 5;
                    }
                    else if (is_numeric($column->getWidth()))
                    {
                        $width = $column->getWidth();
                    }

                    $widths[] = $width;
                }

                $table = new \TTableWriterXLS($widths);
                $table->addStyle('title',  'Helvetica', '10', 'B', '#ffffff', '#617FC3');
                $table->addStyle('data',   'Helvetica', '10', '',  '#000000', '#FFFFFF', 'LR');

                $table->addRow();

                foreach ($titles as $title)
                {
                    $table->addCell($title, 'center', 'title');
                }

                $this->limit = 0;
                $objects = $this->onReload();

                TTransaction::open(self::$database);
                if ($objects)
                {
                    foreach ($objects as $object)
                    {
                        $table->addRow();

                        foreach ($this->linhaExportacao($object) as $value)
                        {
                            $table->addCell($value, 'center', 'data');
                        }
                    }
                }
                $table->save($output);
                TTransaction::close();

                TPage::openFile($output);
            }
            else
            {
                throw new Exception(_t('Permission denied') . ': ' . $output);
            }
        }
        catch (Exception $e) // in case of exception
        {
            new TMessage('error', $e->getMessage()); // shows the exception error message
        }
    }

    /**
     * Valores de uma linha para CSV/XLS, na ordem das colunas e ja em texto
     * (sem o HTML dos selos).
     */
    private function linhaExportacao($object): array
    {
        $situacao = empty($object->situacao) ? 'NUNCA' : $object->situacao;

        return [
            $object->id,
            $object->nome,
            $object->cpf_cnpj,
            $object->telefone,
            $object->email,
            $object->grupos,
            self::situacoes()[$situacao] ?? $situacao,
            empty($object->ultima_sincronizacao) ? '' : TDateTime::convertToMask($object->ultima_sincronizacao, 'yyyy-mm-dd hh:ii:ss', 'dd/mm/yyyy hh:ii'),
            $object->mensagem,
        ];
    }

    /**
     * Register the filter in the session
     */
    public function onSearch($param = null)
    {
        if (!empty($param['__sem_formulario']))
        {
            $formulario = [];
        }
        elseif ((isset($param['static']) && ($param['static'] == '1')) || !empty($param['globalSearch']))
        {
            $formulario = $this->datagrid_form->getData();
        }
        else
        {
            $formulario = $this->form->getData();
        }
        // filtros que se somam: cabecalho das colunas, cortina e botoes rapidos (FiltroLista)
        $data = FiltroLista::acumular(__CLASS__, $formulario, $param);
        $filters = [];

        foreach (['cpf_cnpj', 'cpf_cnpj_col', 'telefone', 'telefone_col'] as $campo)
        {
            if (isset($data->$campo) && is_scalar($data->$campo) && $data->$campo !== '')
            {
                $data->$campo = preg_replace('/\D/', '', $data->$campo);
            }
        }

        TSession::setValue(__CLASS__.'_filter_data', NULL);
        TSession::setValue(__CLASS__.'_filters', NULL);

        $texto = function ($valor) {
            return isset($valor) && is_scalar($valor) && $valor !== '';
        };

        foreach (['nome' => 'nome', 'nome_col' => 'nome'] as $campo => $coluna)
        {
            if ($texto($data->$campo ?? null))
            {
                $busca = str_replace(' ', '%', TratamentosService::removerAcentos($data->$campo));
                $filters[] = new TFilter('unaccent(CAST(nome AS TEXT))', 'ilike', '%' . TratamentosService::removerAcentos((string) $busca) . '%');
            }
        }

        foreach (['cpf_cnpj' => 'cpf_cnpj', 'cpf_cnpj_col' => 'cpf_cnpj', 'telefone' => 'telefone', 'telefone_col' => 'telefone', 'email' => 'email', 'email_col' => 'email'] as $campo => $coluna)
        {
            if ($texto($data->$campo ?? null))
            {
                $filters[] = new TFilter($coluna, 'ilike', "%{$data->$campo}%");
            }
        }

        foreach (['situacao', 'situacao_col'] as $campo)
        {
            if ($texto($data->$campo ?? null))
            {
                $filters[] = ($data->$campo === 'NUNCA')
                    ? new TFilter('situacao', 'is', null)
                    : new TFilter('situacao', '=', $data->$campo);
            }
        }

        if ($texto($data->global_filter ?? null))
        {
            $globalCriteria = new TCriteria();

            $globalCriteria->add(new TFilter('unaccent(CAST(nome AS TEXT))', 'ilike', '%' . TratamentosService::removerAcentos((string) $data->global_filter) . '%'), ' OR ');
            $globalCriteria->add(new TFilter('unaccent(CAST(telefone AS TEXT))', 'ilike', '%' . TratamentosService::removerAcentos((string) $data->global_filter) . '%'), ' OR ');
            $globalCriteria->add(new TFilter("regexp_replace(COALESCE(cpf_cnpj, ''), '\\D', '', 'g')", 'ilike', '%' . (preg_replace('/\\D/', '', (string) $data->global_filter) ?: TratamentosService::removerAcentos((string) $data->global_filter)) . '%'), ' OR ');

            $filters[] = $globalCriteria;
        }

        $this->button_filtros->style = 'position: relative';
        $countFiltros = count($filters);

        if ($countFiltros)
        {
            $this->button_filtros->setLabel('Filtros'. "<span class='badge badge-success' style='position: absolute'>{$countFiltros}<span>");
        }

        // fill the form with data again (os dois formularios mostram os filtros somados)
        $this->datagrid_form->setData($data);
        $this->form->setData($data);

        // keep the search data in the session
        TSession::setValue(__CLASS__.'_filter_data', $data);
        TSession::setValue(__CLASS__.'_filters', $filters);

        if (isset($param['static']) && ($param['static'] == '1') )
        {
            $class = get_class($this);
            $onReloadParam = ['offset' => 0, 'first_page' => 1, 'target_container' => $param['target_container'] ?? null];
            AdiantiCoreApplication::loadPage($class, 'onReload', $onReloadParam);
            TScript::create('$(".select2").prev().select2("close");');
        }
        else
        {
            $this->onReload(['offset' => 0, 'first_page' => 1]);
        }
        if(!empty($data->global_filter)){
            TScript::create('$("[name=global_filter]").focus().each(function() {
                if (this.setSelectionRange) {
                    this.setSelectionRange(this.value.length, this.value.length);
                }
            });');
        }
    }

    /**
     * Load the datagrid with data
     */
    public function onReload($param = NULL)
    {
        try
        {
            // open a transaction with database 'escritorio'
            TTransaction::open(self::$database);

            $repository = new TRepository(self::$activeRecord);

            $criteria = clone $this->filter_criteria;

            if (empty($param['order']))
            {
                $param['order'] = 'id';
            }

            if (empty($param['direction']))
            {
                $param['direction'] = 'desc';
            }

            $criteria->setProperties($param); // order, offset
            $criteria->setProperty('limit', $this->limit);

            if($filters = TSession::getValue(__CLASS__.'_filters'))
            {
                foreach ($filters as $filter)
                {
                    $criteria->add($filter);
                }
            }

            // load the objects according to criteria
            $objects = $repository->load($criteria, FALSE);

            $this->datagrid->clear();
            if ($objects)
            {
                // iterate the collection of active records
                foreach ($objects as $object)
                {
                    $row = $this->datagrid->addItem($object);
                    $row->id = "row_{$object->id}";
                }
            }

            // reset the criteria for record count
            $criteria->resetProperties();
            $count= $repository->count($criteria);

            $this->pageNavigation->setCount($count); // count of records
            $this->pageNavigation->setProperties($param); // order, page
            $this->pageNavigation->setLimit($this->limit); // limit

            $this->datagrid->initPopoverHeaderFilters();

            // close the transaction
            TTransaction::close();
            // faixa "Filtros aplicados": cortina, botoes rapidos e funil do cabecalho (FiltroLista)
            FiltroLista::faixa(__CLASS__, $this->form ?? null, $this->datagrid_form ?? null, $this->datagrid);
            $this->loaded = true;

            return $objects;
        }
        catch (Exception $e) // in case of exception
        {
            // shows the exception error message
            new TMessage('error', $e->getMessage());
            // undo all pending operations
            TTransaction::rollback();
        }
    }

    public function onShow($param = null)
    {
        $this->onClearFilters($param);
    }

    /**
     * method show()
     * Shows the page
     */
    public function show()
    {
        // check if the datagrid is already loaded
        if (!$this->loaded AND (!isset($_GET['method']) OR !(in_array($_GET['method'],  $this->showMethods))) )
        {
            if (func_num_args() > 0)
            {
                $this->onReload( func_get_arg(0) );
            }
            else
            {
                $this->onReload();
            }
        }
        parent::show();
    }
}
