<?php
// tests/apmail/EmailHtmlLimpoTest.php
// HTML de e-mail e conteudo nao confiavel (12/11/2026): lista de permitidos. Sai o que executa, carrega de fora ou envia dados;
// fica a formatacao comum. Imagens: cid (anexo) e externas viram texto; data:image fica.
require __DIR__ . '/../bootstrap.php';

$l = function (string $h) { return EmailHtmlLimpo::limpar($h); };

igual('evento onclick sai', '<p>Oi</p>', $l('<p onclick="alert(1)">Oi</p>'));
igual('script sai com o conteudo', '<p>a</p><p>b</p>', $l('<p>a</p><script>alert(1)</script><p>b</p>'));
igual('link javascript: perde o endereco', '<a>clique</a>', $l('<a href="javascript:alert(1)">clique</a>'));
igual('link aparece mas sem endereco (nao leva a lugar nenhum)', '<a>site</a>', $l('<a href="https://a.com/x?y=1&z=2" target="_top">site</a>'));
igual('botao feito de link: estilo mantido, sem endereco', '<a style="background-color:#4CAF50;color:#fff;padding:8px 16px;border-radius:4px">Confirmar</a>',
      $l('<a href="https://curciol.com/confirmar?t=1" style="background-color:#4CAF50;color:#fff;padding:8px 16px;border-radius:4px">Confirmar</a>'));
igual('<button> vira texto com o mesmo estilo', '<span style="background:#e53935;color:#fff">Cancelar</span>', $l('<button type="submit" onclick="x()" style="background:#e53935;color:#fff">Cancelar</button>'));
igual('bloco <style> e classes mantidos, sem url(), @import e expression', '<style>.btn{color:red;background:none}.x{}</style><a class="btn primario">Ok</a>',
      $l('<style>@import url(https://x/a.css);.btn{color:red;background:url(https://x/y.png)}.x{width:expression(alert(1))}</style><a class="btn primario" href="https://x">Ok</a>'));
igual('classe com caracteres estranhos sai', '<p>a</p>', $l('<p class="a&quot; onmouseover=&quot;x">a</p>'));
igual('mailto tambem sem endereco', '<a>a@b.com</a>', $l('<a href="mailto:a@b.com">a@b.com</a>'));
igual('imagem anexa (cid) vira texto', '<p><span class="apm-img">[imagem do e-mail]</span></p>', $l('<p><img src="cid:logo"></p>'));
igual('imagem externa vira texto (nao carrega)', '<span class="apm-img">[imagem externa]</span>', $l('<img src="https://rastreio.com/pixel.png" width="1">'));
igual('imagem data: fica', '<img src="data:image/png;base64,iVBORw0KGgo=" alt="x">', $l('<img src="data:image/png;base64,iVBORw0KGgo=" alt="x" onerror="alert(1)">'));
igual('data: que nao e imagem sai', '<span class="apm-img">[imagem do e-mail]</span>', $l('<img src="data:text/html;base64,PHNjcmlwdD4=">'));
igual('style com url() sai inteiro', '<div>x</div>', $l('<div style="background:url(https://x/y.png)">x</div>'));
igual('style comum fica', '<p style="color:red;font-weight:bold">x</p>', $l('<p style="color:red;font-weight:bold">x</p>'));
igual('style com expression sai', '<p>x</p>', $l('<p style="width:expression(alert(1))">x</p>'));
igual('formulario some', '<p>a</p>', $l('<p>a</p><form action="https://x"><input name="s"><button>ok</button></form>'));
igual('iframe, object, embed e svg somem', '<p>a</p>', $l('<p>a</p><iframe src="https://x"></iframe><object></object><embed src="x"><svg><script>1</script></svg>'));
igual('tabela e negrito ficam', '<table border="0" cellpadding="2"><tbody><tr><td align="center"><b>x</b></td></tr></tbody></table>',
      $l('<table border="0" cellpadding="2"><tbody><tr><td align="center"><b>x</b></td></tr></tbody></table>'));
igual('listas e citacao ficam', '<ul><li>a</li></ul><blockquote>b</blockquote>', $l('<ul><li>a</li></ul><blockquote>b</blockquote>'));
igual('tag desconhecida: fica so o texto', '<p>texto</p>', $l('<p><custom-tag>texto</custom-tag></p>'));
igual('acentos preservados', '<p>Ação — São Paulo</p>', $l('<p>Ação — São Paulo</p>'));
igual('comentario sai', '<p>a</p>', $l('<p>a</p><!-- [if mso]>x<![endif] -->'));
igual('meta, link e base somem; style vira so o CSS limpo', '<style>p{color:red}</style><p>a</p>', $l('<html><head><meta http-equiv="refresh" content="0;url=https://x"><link rel="stylesheet" href="x"><base href="https://x"><style>p{color:red}</style></head><body><p>a</p></body></html>'));
igual('vazio', '', $l(''));
igual('so texto: escapado', 'a &lt; b', $l('a < b'));

// 14/12/2026: historico citado separado da resposta (a tela mostra recolhido)
$s = function (string $h) { return EmailHtmlLimpo::separarHistorico(EmailHtmlLimpo::limpar($h)); };
$outlook = '<div><p>Obrigado, recebido.</p><p>Kleber</p></div><p> </p><div><div style="border:none;border-top:solid #E1E1E1 1.0pt"><p><b><span>De:</span></b><span> Silvério &lt;s@x.com&gt;<br><b>Enviada em:</b> quarta-feira, 2 de setembro de 2026 07:10<br><b>Para:</b> k@c.com</span></p></div><p>Segue o contrato.</p></div>';
[$r, $hist] = $s($outlook);
igual('Outlook: resposta fica', true, strpos($r, 'Obrigado, recebido.') !== false && strpos($r, 'Enviada em') === false);
igual('Outlook: historico comeca na borda e leva o resto', true, strpos($hist, 'border-top') !== false && strpos($hist, 'Segue o contrato.') !== false && strpos($hist, 'Silvério') !== false);
[$r, $hist] = $s('<div>Recebido.<br><br>Gabriel<br><br>-----Mensagem original-----<br>De: Kleber &lt;k@c.com&gt;<br>Enviada em: quarta-feira<br>Assunto: X<br><br>Texto antigo</div>');
igual('Mensagem original no meio do texto: resposta', true, strpos($r, 'Recebido.') !== false && strpos($r, 'Mensagem original') === false);
igual('Mensagem original no meio do texto: historico', true, strpos($hist, '-----Mensagem original-----') === 0 && strpos($hist, 'Texto antigo') !== false);
[$r, $hist] = $s('<div dir="auto">Podemos conversar amanhã.</div><div><br><div>Em 10 de fev. de 2022 18:18, Roberto &lt;r@y.com&gt; escreveu:<br><blockquote>Dr. Kleber, há possibilidade?</blockquote></div></div>');
igual('escreveu: resposta', true, strpos($r, 'Podemos conversar amanhã.') !== false && strpos($r, 'escreveu') === false);
igual('escreveu: historico com a citacao', true, strpos($hist, 'escreveu:') !== false && strpos($hist, 'possibilidade') !== false);
[$r, $hist] = $s('<p>Oi</p><hr><p><b>From:</b> A<br><b>Sent:</b> Monday<br>old</p>');
igual('linha hr antes do cabecalho vai junto', true, strpos($hist, '<hr>') === 0 && strpos($r, '<hr>') === false);
igual('sem marcador: nada muda', ['<p>Bom dia, segue.</p>', ''], $s('<p>Bom dia, segue.</p>'));
igual('encaminhado sem comentario: nada muda', '', $s('<p><b>De:</b> A<br><b>Enviada em:</b> ontem</p><p>texto</p>')[1]);
igual('style do e-mail fica na resposta', true, strpos($s('<style>p{color:red}</style><p>Ok</p><p>-----Original Message-----<br>x</p>')[0], '<style>p{color:red}</style>') === 0);
igual('"De:" no meio de frase nao corta', '', $s('<p>Conforme a lista De: itens pedidos, a Data: fica para depois.</p>')[1]);

fim();
