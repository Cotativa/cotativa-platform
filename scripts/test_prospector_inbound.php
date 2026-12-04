<?php
declare(strict_types=1);

require dirname(__DIR__).'/admin/app/prospector_agents/responses.php';

function check(bool $yes,string $description): void {
    if(!$yes){fwrite(STDERR,"FAIL: ".$description."\n");exit(1);}
    echo "OK: ".$description."\n";
}

$plain="Olá, quero falar sobre um site.\nPodemos conversar por e-mail?";
$boundary='cotativa-test-boundary';
$raw="From: Empresa <cliente@exemplo.com>\r\n"
    ."To: atendimento@cotativa.com\r\n"
    ."Subject: =?UTF-8?B?".base64_encode("Re: Oportunidade")."?=\r\n"
    ."Message-ID: <test@example.com>\r\n"
    ."MIME-Version: 1.0\r\n"
    ."Content-Type: multipart/mixed; boundary=\"".$boundary."\"\r\n\r\n"
    ."--".$boundary."\r\n"
    ."Content-Type: multipart/alternative; boundary=\"alt\"\r\n\r\n"
    ."--alt\r\nContent-Type: text/plain; charset=UTF-8\r\n"
    ."Content-Transfer-Encoding: base64\r\n\r\n"
    .chunk_split(base64_encode($plain))."\r\n"
    ."--alt\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n"
    ."<p>Olá, <strong>cliente</strong></p><script>alert('unsafe')</script>\r\n"
    ."--alt--\r\n"
    ."--".$boundary."\r\nContent-Type: application/pdf; name=\"proposta.pdf\"\r\n"
    ."Content-Disposition: attachment; filename=\"proposta.pdf\"\r\n"
    ."Content-Transfer-Encoding: base64\r\n\r\n".base64_encode("PDF SIMULADO")."\r\n"
    ."--".$boundary."--\r\n";
$parsed=adm_prospector_inbound_parse_message($raw);
check($parsed['body']===$plain,'prefer decoded text/plain over HTML');
check(count($parsed['attachments'])===1,'attachment listed once');
check($parsed['attachments'][0]['filename']==='proposta.pdf','attachment filename');
check($parsed['attachments'][0]['data']==='PDF SIMULADO','attachment bytes decoded');
check(!str_contains($parsed['body'],'<script>'),'HTML cannot execute in plain view');

$htmlRaw="From: <test@example.com>\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n"
    ."<p>Bom dia</p><script>alert('XSS')</script><p>Solicito informações</p>";
$html=adm_prospector_inbound_parse_message($htmlRaw);
check(str_contains($html['body'],'Bom dia') && str_contains($html['body'],'Solicito informações'),'HTML fallback is readable');
check(!str_contains($html['body'],'alert('),'unsafe HTML stripped');

check(adm_prospector_response_classify('cliente@example.com','Resposta','Obrigado',[
    'auto-submitted'=>'auto-replied'
])==='auto_reply','Auto-Submitted blocks automatic responses');
check(adm_prospector_response_classify('mailer-daemon@example.com','Undelivered mail returned','5.1.1 unknown user')==='bounce_hard',
    'hard bounce classified');
check(adm_prospector_response_classify('cliente@example.com','Re:','Gostaria de saber sobre o serviço')==='reply' ||
      adm_prospector_response_classify('cliente@example.com','Re:','Gostaria de saber sobre o serviço')==='interested',
      'human response remains commercial');
check(!adm_prospector_inbound_should_forward(['id'=>1],'atendimento@cotativa.com',
    'cliente@example.com','bounce_hard'),'bounce never eligible to forward');
check(!adm_prospector_inbound_should_forward(['id'=>1],'atendimento@cotativa.com',
    'cliente@example.com','auto_reply'),'automatic response never eligible');
check(!adm_prospector_inbound_should_forward(null,'atendimento@cotativa.com',
    'cliente@example.com','reply'),'unmatched lead never eligible');
check(!adm_prospector_inbound_should_forward(['id'=>1],'contato@cotativa.com',
    'cliente@example.com','reply'),'main inbox never loops into itself');
check(adm_prospector_inbound_after_cutover('2026-11-09 00:00:00','2026-11-08 23:59:59'),
    'new replies are eligible after cutover');
check(!adm_prospector_inbound_after_cutover('2026-11-08 21:00:00','2026-11-09 00:00:00'),
    'old backlog is never forwarded');
check(!adm_prospector_inbound_after_cutover('','2026-11-09 00:00:00'),
    'undated messages are never forwarded');
check(!adm_prospector_inbound_after_cutover('2026-11-09 00:00:00',''),
    'missing cutover marker fails closed');
echo "Prospector inbound MIME smoke tests passed.\n";
