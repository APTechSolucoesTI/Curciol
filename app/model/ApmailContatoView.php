<?php

/**
 * Pessoas dos grupos enviados ao APMail (e as ja enviadas) com o ultimo envio (view apmail_contato_view), 11/12/2026.
 */
class ApmailContatoView extends TRecord
{
    const TABLENAME  = 'apmail_contato_view';
    const PRIMARYKEY = 'id';
    const IDPOLICY   =  'max'; // {max, serial}

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('nome');
        parent::addAttribute('cpf_cnpj');
        parent::addAttribute('email');
        parent::addAttribute('telefone');
        parent::addAttribute('grupos');
        parent::addAttribute('contatos_com_email');
        parent::addAttribute('ultima_sincronizacao');
        parent::addAttribute('ultima_operacao');
        parent::addAttribute('situacao');
        parent::addAttribute('mensagem');
        parent::addAttribute('apmail_contato_id');
    }
}
