<?php

/**
 * Envio de uma pessoa como contato ao APMail (ApmailContatoService), 11/12/2026. Uma linha por tentativa.
 */
class ApmailContatoLog extends TRecord
{
    const TABLENAME  = 'apmail_contato_log';
    const PRIMARYKEY = 'id';
    const IDPOLICY   =  'serial'; // {max, serial}

    const ORIGEM_CADASTRO = 'CADASTRO';
    const ORIGEM_EXCLUSAO = 'EXCLUSAO';
    const ORIGEM_LOTE     = 'SINCRONIZAR_TODOS';
    const ORIGEM_TELA     = 'TELA';

    // o que o APMail fez (status da API)
    const OPERACAO_CRIADO       = 'CRIADO';
    const OPERACAO_ATUALIZADO   = 'ATUALIZADO';
    const OPERACAO_VINCULADO    = 'VINCULADO';
    const OPERACAO_IGUAL        = 'SEM_ALTERACAO';
    const OPERACAO_DESVINCULADO = 'DESVINCULADO';
    const OPERACAO_NENHUMA      = 'NENHUMA';

    const SITUACAO_SUCESSO   = 'SUCESSO';      // contato igual ao da Curciol
    const SITUACAO_AVISO     = 'AVISO';        // enviado, com e-mail em conflito ou valor invalido ignorado
    const SITUACAO_IGNORADO  = 'IGNORADO';     // nada no APMail (sem e-mail valido, fora dos grupos, integracao desligada)
    const SITUACAO_ERRO      = 'ERRO';         // o APMail nao respondeu ou recusou: refazer pelo "Sincronizar todos"

    public function __construct($id = NULL, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('pessoa_id');
        parent::addAttribute('origem');
        parent::addAttribute('operacao');
        parent::addAttribute('situacao');
        parent::addAttribute('apmail_contato_id');
        parent::addAttribute('emails');
        parent::addAttribute('conflitos');
        parent::addAttribute('http_status');
        parent::addAttribute('mensagem');
        parent::addAttribute('data_criacao');
        parent::addAttribute('usuario_id');
    }
}
