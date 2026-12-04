<?php

declare(strict_types=1);

$token=trim((string)($_GET['t'] ?? ''));
$query=array('documento'=>'1');
if($token!=='') $query['t']=$token;
if(!empty($_GET['view'])) $query['view']='1';
if(!empty($_GET['download'])) $query['download']='1';

header('Location: /pagamento.php?'.http_build_query($query), true, 302);
exit;
