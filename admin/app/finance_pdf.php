<?php

declare(strict_types=1);

/**
 * Dependency-free finance PDF renderer.
 * Produces a compact A4 PDF using built-in PDF Type1 fonts and optionally
 * embeds the existing Cotativa PNG/JPEG logo through GD when available.
 */

function finance_pdf_money($value): string
{
    return 'R$ ' . number_format((float)$value,2,',','.');
}

function finance_pdf_text($value): string
{
    $text=trim((string)$value);
    if($text==='') return '';
    if(function_exists('iconv')){
        $converted=@iconv('UTF-8','Windows-1252//TRANSLIT',$text);
        if($converted!==false) return $converted;
    }
    return preg_replace('/[^\x20-\x7E]/','?', $text) ?? $text;
}

function finance_pdf_escape($value): string
{
    $text=finance_pdf_text($value);
    return str_replace(array('\\','(',')',chr(13),chr(10)),array('\\\\','\\(','\\)',' ',' '),$text);
}

function finance_pdf_strlen_utf8(string $value): int
{
    if(function_exists('mb_strlen')) return (int)mb_strlen($value,'UTF-8');
    return strlen($value);
}

function finance_pdf_wrap(string $text,int $maxChars): array
{
    $text=trim(preg_replace('/\s+/u',' ',$text) ?? $text);
    if($text==='') return array();
    $words=preg_split('/\s+/u',$text) ?: array($text);
    $lines=array();
    $line='';
    foreach($words as $word){
        $candidate=$line===''?$word:($line.' '.$word);
        if(finance_pdf_strlen_utf8($candidate)<=$maxChars){
            $line=$candidate;
            continue;
        }
        if($line!=='') $lines[]=$line;
        $line=$word;
    }
    if($line!=='') $lines[]=$line;
    return $lines;
}

function finance_pdf_substr_utf8(string $value,int $start,int $length): string
{
    if(function_exists('mb_substr')) return (string)mb_substr($value,$start,$length,'UTF-8');
    return substr($value,$start,$length);
}

function finance_pdf_ellipsize(string $value,int $maxChars): string
{
    $value=trim($value);
    if($maxChars<=3 || finance_pdf_strlen_utf8($value)<=$maxChars) return $value;
    return rtrim(finance_pdf_substr_utf8($value,0,$maxChars-3)).'...';
}

function finance_pdf_fit_reference_title(string $text): array
{
    $options=array(
        array('size'=>13.5,'max_chars'=>58,'leading'=>16.5),
        array('size'=>12.4,'max_chars'=>64,'leading'=>15.2),
        array('size'=>11.3,'max_chars'=>70,'leading'=>14.0)
    );

    foreach($options as $option){
        $lines=finance_pdf_wrap($text,(int)$option['max_chars']);
        if(count($lines)<=2){
            return array(
                'lines'=>$lines ?: array($text),
                'size'=>(float)$option['size'],
                'leading'=>(float)$option['leading']
            );
        }
    }

    $last=$options[count($options)-1];
    $lines=finance_pdf_wrap($text,(int)$last['max_chars']);
    $lines=array_slice($lines,0,2);
    if(!$lines) $lines=array($text);
    $lastIndex=count($lines)-1;
    $lines[$lastIndex]=finance_pdf_ellipsize((string)$lines[$lastIndex],(int)$last['max_chars']);

    return array(
        'lines'=>$lines,
        'size'=>(float)$last['size'],
        'leading'=>(float)$last['leading']
    );
}

function finance_pdf_cmd_text(float $x,float $y,string $text,float $size=10.0,string $font='F1',string $color='0.12 0.18 0.26'): string
{
    return $color." rg\nBT /".$font." ".number_format($size,2,'.','')." Tf 1 0 0 1 ".number_format($x,2,'.','')." ".number_format($y,2,'.','')." Tm (".finance_pdf_escape($text).") Tj ET\n";
}

function finance_pdf_cmd_line(float $x1,float $y1,float $x2,float $y2,string $color='0.86 0.89 0.93',float $width=1.0): string
{
    return $color." RG ".number_format($width,2,'.','')." w ".number_format($x1,2,'.','')." ".number_format($y1,2,'.','')." m ".number_format($x2,2,'.','')." ".number_format($y2,2,'.','')." l S\n";
}

function finance_pdf_cmd_rect(float $x,float $y,float $w,float $h,string $fill='0.97 0.98 0.99',string $stroke='0.88 0.90 0.93',float $width=1.0): string
{
    return "q ".$fill." rg ".$stroke." RG ".number_format($width,2,'.','')." w ".number_format($x,2,'.','')." ".number_format($y,2,'.','')." ".number_format($w,2,'.','')." ".number_format($h,2,'.','')." re B Q\n";
}

function finance_pdf_cmd_wrapped(float $x,float $y,string $text,int $maxChars,float $size=9.5,string $font='F1',float $leading=13.0,string $color='0.25 0.32 0.40',int $maxLines=4): array
{
    $commands='';
    $lines=finance_pdf_wrap($text,$maxChars);
    if(count($lines)>$maxLines){
        $lines=array_slice($lines,0,$maxLines);
        $last=$lines[$maxLines-1];
        if(finance_pdf_strlen_utf8($last)>3) $last=rtrim(substr($last,0,max(0,strlen($last)-3))).'...';
        $lines[$maxLines-1]=$last;
    }
    foreach($lines as $line){
        $commands.=finance_pdf_cmd_text($x,$y,$line,$size,$font,$color);
        $y-=$leading;
    }
    return array($commands,$y);
}

function finance_pdf_logo_jpeg(?string $path,array $background=array(8,38,64)): ?array
{
    if(!$path || !is_file($path)) return null;

    $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
    if(in_array($ext,array('jpg','jpeg'),true)){
        $bytes=@file_get_contents($path);
        $info=$bytes!==false && function_exists('getimagesizefromstring')?@getimagesizefromstring($bytes):false;
        if($bytes!==false && is_array($info) && !empty($info[0]) && !empty($info[1])){
            return array('bytes'=>$bytes,'width'=>(int)$info[0],'height'=>(int)$info[1]);
        }
    }

    if($ext!=='png' || !function_exists('imagecreatefrompng') || !function_exists('imagejpeg')) return null;
    $src=@imagecreatefrompng($path);
    if(!$src) return null;
    $w=imagesx($src); $h=imagesy($src);
    if($w<=0 || $h<=0){ imagedestroy($src); return null; }

    $canvas=imagecreatetruecolor($w,$h);
    if(!$canvas){ imagedestroy($src); return null; }

    $r=max(0,min(255,(int)($background[0] ?? 8)));
    $g=max(0,min(255,(int)($background[1] ?? 38)));
    $b=max(0,min(255,(int)($background[2] ?? 64)));
    $bg=imagecolorallocate($canvas,$r,$g,$b);
    imagefilledrectangle($canvas,0,0,$w,$h,$bg);
    imagealphablending($canvas,true);
    imagesavealpha($src,true);
    imagecopy($canvas,$src,0,0,0,0,$w,$h);

    ob_start();
    imagejpeg($canvas,null,96);
    $bytes=(string)ob_get_clean();
    imagedestroy($canvas);
    imagedestroy($src);
    if($bytes==='') return null;

    return array('bytes'=>$bytes,'width'=>$w,'height'=>$h);
}

function finance_pdf_render(array $doc,?string $logoPath=null): string
{
    $type=(string)($doc['document_type'] ?? 'billing_statement');
    $isReceipt=$type==='receipt';
    $title=$isReceipt?'RECIBO DE PAGAMENTO':'NOTA DE FATURAMENTO';
    $subtitle=$isReceipt?'Comprovante de recebimento':'Demonstrativo de cobranca';
    $number=(string)($doc['document_number'] ?? '');
    $issue=(string)($doc['issue_date'] ?? date('d/m/Y'));

    $navy='0.031 0.149 0.251';
    $navyDark='0.020 0.105 0.188';
    $green='0.075 0.780 0.255';
    $greenDark='0.020 0.560 0.210';
    $ink='0.035 0.105 0.205';
    $muted='0.34 0.43 0.54';
    $soft='0.965 0.978 0.988';
    $line='0.82 0.87 0.91';

    $c='';

    // Premium header
    $c.=finance_pdf_cmd_rect(0,700,595,142,$navy,$navy,0);
    $c.="q 0.025 0.325 0.310 rg 514 700 m 595 781 l 595 700 l h f Q\n";
    $c.="q ".$green." rg 548 700 m 595 747 l 595 719 l 576 700 l h f Q\n";
    $c.=finance_pdf_cmd_line(352,724,352,818,'0.12 0.27 0.38',0.8);

    $logo=finance_pdf_logo_jpeg($logoPath,array(8,38,64));
    if($logo){
        $ratio=$logo['width']>0?($logo['height']/$logo['width']):0.15;
        $drawW=274.0;
        $drawH=min(46.0,max(34.0,$drawW*$ratio));
        $c.="q ".number_format($drawW,2,'.','')." 0 0 ".number_format($drawH,2,'.','')." 36 ".number_format(780-$drawH/2,2,'.','')." cm /Im1 Do Q\n";
    }else{
        $c.=finance_pdf_cmd_text(38,782,'COTATIVA',25,'F2','1 1 1');
        $c.=finance_pdf_cmd_text(39,761,'TECNOLOGIA PARA NEGOCIOS',8.5,'F2',$green);
    }

    $c.=finance_pdf_cmd_text(38,730,'O meu negocio e vender o seu.',10.2,'F3','0.92 0.96 0.99');
    $c.=finance_pdf_cmd_line(38,718,94,718,$green,2.0);

    $c.=finance_pdf_cmd_text(376,803,$title,14.2,'F2','1 1 1');
    $c.=finance_pdf_cmd_text(376,782,$subtitle,9.1,'F1','0.80 0.88 0.94');
    $c.=finance_pdf_cmd_line(376,765,409,765,$green,2.0);
    $c.=finance_pdf_cmd_text(376,738,$number,13.0,'F2','0.40 0.95 0.63');

    // Client / issue
    $c.=finance_pdf_cmd_text(38,670,'CLIENTE',8.2,'F2','0.39 0.48 0.59');
    $client=(string)($doc['client_name'] ?? 'Cliente');
    $company=(string)($doc['company_name'] ?? '');
    $c.=finance_pdf_cmd_text(38,646,$client,15.5,'F2',$ink);
    if($company!=='' && $company!==$client) $c.=finance_pdf_cmd_text(38,625,$company,10.0,'F1','0.28 0.38 0.49');

    $clientDoc=(string)($doc['client_document'] ?? '');
    $clientEmail=(string)($doc['client_email'] ?? '');
    $clientPhone=(string)($doc['client_phone'] ?? '');
    $lineParts=array();
    if($clientDoc!=='') $lineParts[]=$clientDoc;
    if($clientEmail!=='') $lineParts[]=$clientEmail;
    if($clientPhone!=='') $lineParts[]=$clientPhone;
    if($lineParts){
        list($contactCmd,$contactY)=finance_pdf_cmd_wrapped(38,606,implode('  |  ',$lineParts),54,8.6,'F1',12,'0.36 0.46 0.58',2);
        $c.=$contactCmd;
    }

    $c.=finance_pdf_cmd_line(354,586,354,670,'0.86 0.90 0.93',0.8);
    $c.=finance_pdf_cmd_text(382,670,'EMISSAO',8.2,'F2','0.39 0.48 0.59');
    $c.=finance_pdf_cmd_text(382,646,$issue,12.5,'F2',$ink);
    if(!empty($doc['competence'])) $c.=finance_pdf_cmd_text(382,622,'Competencia: '.(string)$doc['competence'],9.2,'F1',$muted);
    if(!empty($doc['due_date'])) $c.=finance_pdf_cmd_text(382,602,'Vencimento: '.(string)$doc['due_date'],9.2,'F1',$muted);

    $c.=finance_pdf_cmd_line(38,572,557,572,$line,1);

    // Commercial reference block
    $service=trim((string)($doc['service'] ?? 'Servicos Cotativa'));
    if($service==='') $service='Servicos Cotativa';
    $referenceTitle=trim((string)($doc['reference_title'] ?? $service));
    if($referenceTitle==='') $referenceTitle=$service;
    $installmentLabel=trim((string)($doc['installment_label'] ?? ''));
    $referenceHeadline=$referenceTitle.($installmentLabel!==''?' · '.$installmentLabel:'');

    $referenceCommands='';
    $referenceCommands.=finance_pdf_cmd_text(56,541,'REFERENCIA',8.2,'F2','0.39 0.48 0.59');

    $titleLayout=finance_pdf_fit_reference_title($referenceHeadline);
    $titleSize=min(12.4,(float)$titleLayout['size']);
    $titleLeading=min(14.8,(float)$titleLayout['leading']);
    $titleY=518.0;
    foreach($titleLayout['lines'] as $titleLine){
        $referenceCommands.=finance_pdf_cmd_text(56,$titleY,(string)$titleLine,$titleSize,'F2','0.08 0.16 0.24');
        $titleY-=$titleLeading;
    }
    $cursorY=$titleY-3.0;

    $services=$doc['services'] ?? array();
    $cleanServices=array();
    if(is_array($services)){
        foreach(array_slice(array_values($services),0,10) as $serviceItem){
            $serviceItem=trim((string)$serviceItem);
            if($serviceItem!=='' && !in_array($serviceItem,$cleanServices,true)) $cleanServices[]=$serviceItem;
        }
    }

    if($cleanServices){
        $referenceCommands.=finance_pdf_cmd_text(56,$cursorY,'ITENS INCLUSOS',7.3,'F2','0.43 0.52 0.61');
        $cursorY-=14.0;

        $split=(int)ceil(count($cleanServices)/2);
        $leftServices=array_slice($cleanServices,0,$split);
        $rightServices=array_slice($cleanServices,$split);
        $rows=max(count($leftServices),count($rightServices));

        for($row=0;$row<$rows;$row++){
            if(isset($leftServices[$row])){
                $referenceCommands.=finance_pdf_cmd_text(56,$cursorY,'+',10.0,'F2',$greenDark);
                $referenceCommands.=finance_pdf_cmd_text(70,$cursorY,finance_pdf_ellipsize((string)$leftServices[$row],34),8.3,'F1',$muted);
            }
            if(isset($rightServices[$row])){
                $referenceCommands.=finance_pdf_cmd_text(304,$cursorY,'+',10.0,'F2',$greenDark);
                $referenceCommands.=finance_pdf_cmd_text(318,$cursorY,finance_pdf_ellipsize((string)$rightServices[$row],34),8.3,'F1',$muted);
            }
            $cursorY-=12.5;
        }
        $cursorY-=4.0;
    }

    $description=trim((string)($doc['description'] ?? ''));
    if($description!==''){
        $referenceCommands.=finance_pdf_cmd_text(56,$cursorY,'DETALHES',7.3,'F2','0.43 0.52 0.61');
        $cursorY-=14.0;
        list($wrappedDesc,$afterDesc)=finance_pdf_cmd_wrapped(56,$cursorY,$description,88,8.7,'F1',12.5,$muted,4);
        $referenceCommands.=$wrappedDesc;
        $cursorY=$afterDesc;
    }

    $financialTop=max(345.0,min(425.0,$cursorY-16.0));
    $accentBottom=max($financialTop+12.0,355.0);
    $accentHeight=max(34.0,548.0-$accentBottom);
    $c.=finance_pdf_cmd_rect(38,$accentBottom,4,$accentHeight,$green,$green,0);
    $c.=$referenceCommands;

    // Financial summary
    $boxH=$isReceipt?124.0:144.0;
    $boxY=$financialTop-$boxH;
    if($boxY<195) $boxY=195;
    $c.=finance_pdf_cmd_rect(38,$boxY,519,$boxH,$soft,'0.79 0.85 0.90',1);
    $c.=finance_pdf_cmd_rect(38,$boxY+$boxH-4,519,4,$green,$green,0);
    $c.=finance_pdf_cmd_text(58,$boxY+$boxH-28,'RESUMO FINANCEIRO',8.6,'F2','0.32 0.43 0.55');

    if($isReceipt){
        $c.=finance_pdf_cmd_text(58,$boxY+67,'Valor recebido',9.1,'F1',$muted);
        $c.=finance_pdf_cmd_text(58,$boxY+35,finance_pdf_money($doc['amount_received'] ?? $doc['amount'] ?? 0),22,'F2',$greenDark);
        $c.=finance_pdf_cmd_line(286,$boxY+27,286,$boxY+78,'0.83 0.87 0.91',0.8);
        $c.=finance_pdf_cmd_text(314,$boxY+67,'Forma de pagamento',9.1,'F1',$muted);
        $c.=finance_pdf_cmd_text(314,$boxY+43,(string)($doc['payment_method'] ?? 'Nao informada'),11.3,'F2',$ink);
        if(!empty($doc['paid_at'])) $c.=finance_pdf_cmd_text(314,$boxY+25,'Recebido em '.(string)$doc['paid_at'],8.8,'F1',$muted);
    }else{
        $labelY=$boxY+82;
        $amountY=$boxY+49;
        $amountDue=max(0.0,(float)($doc['amount_due'] ?? 0));
        $statusLabel=(string)($doc['status_label'] ?? '');

        if($amountDue<=0.001){
            $col1=58.0;
            $col2=326.0;
            $c.=finance_pdf_cmd_text($col1,$labelY,'Valor da cobranca',9.0,'F1',$muted);
            $c.=finance_pdf_cmd_text($col1,$amountY,finance_pdf_money($doc['amount_total'] ?? $doc['amount'] ?? 0),20,'F2',$ink);
            $c.=finance_pdf_cmd_line(297,$boxY+38,297,$boxY+92,'0.83 0.87 0.91',0.8);
            $c.=finance_pdf_cmd_text($col2,$labelY,'Ja recebido',9.0,'F1',$muted);
            $c.=finance_pdf_cmd_text($col2,$amountY,finance_pdf_money($doc['amount_paid'] ?? 0),20,'F2',$greenDark);
        }else{
            $col1=58.0; $col2=232.0; $col3=406.0;
            $c.=finance_pdf_cmd_text($col1,$labelY,'Valor da cobranca',9.0,'F1',$muted);
            $c.=finance_pdf_cmd_text($col1,$amountY,finance_pdf_money($doc['amount_total'] ?? $doc['amount'] ?? 0),20,'F2',$ink);
            $c.=finance_pdf_cmd_line(211,$boxY+38,211,$boxY+92,'0.83 0.87 0.91',0.8);
            $c.=finance_pdf_cmd_text($col2,$labelY,'Ja recebido',9.0,'F1',$muted);
            $c.=finance_pdf_cmd_text($col2,$amountY,finance_pdf_money($doc['amount_paid'] ?? 0),20,'F2','0.06 0.33 0.58');
            $c.=finance_pdf_cmd_line(385,$boxY+38,385,$boxY+92,'0.83 0.87 0.91',0.8);
            $c.=finance_pdf_cmd_text($col3,$labelY,'Saldo',9.0,'F1',$muted);
            $balanceColor=$statusLabel==='Vencida'?'0.78 0.18 0.13':'0.64 0.40 0.06';
            $c.=finance_pdf_cmd_text($col3,$amountY,finance_pdf_money($amountDue),20,'F2',$balanceColor);
        }
    }

    $status=(string)($doc['status_label'] ?? '');
    if($status!==''){
        $statusColor=$greenDark;
        if(in_array($status,array('Vencida','Cancelada'),true)) $statusColor='0.74 0.17 0.14';
        elseif(in_array($status,array('Parcial','Em aberto','Vence hoje'),true)) $statusColor='0.62 0.39 0.06';
        $c.=finance_pdf_cmd_line(58,$boxY+24,537,$boxY+24,'0.84 0.88 0.92',0.8);
        $c.=finance_pdf_cmd_text(58,$boxY+8,'Status: '.$status,9.2,'F2',$statusColor);
    }

    // Subtle brand watermark in open space
    $watermark=(bool)($doc['watermark'] ?? true);
    if($watermark && $boxY>250){
        $c.=finance_pdf_cmd_text(300,145,'COTATIVA',48,'F2','0.955 0.965 0.975');
    }

    $noteY=$boxY-30;
    if($isReceipt){
        $receiptText='Declaramos o recebimento do valor acima referente ao servico descrito neste documento.';
        list($receiptCmd,$noteY2)=finance_pdf_cmd_wrapped(38,$noteY,$receiptText,95,9.0,'F1',13,'0.27 0.35 0.43',3);
        $c.=$receiptCmd;
        $noteY=$noteY2-5;
    }

    $notes=(string)($doc['notes'] ?? '');
    if($notes!=='' && $noteY>112){
        $c.=finance_pdf_cmd_text(38,$noteY,'OBSERVACOES',8,'F2','0.40 0.48 0.58');
        list($notesCmd,$noteAfter)=finance_pdf_cmd_wrapped(38,$noteY-17,$notes,95,8.5,'F1',12,'0.35 0.43 0.51',3);
        $c.=$notesCmd;
    }

    // Premium footer
    $c.=finance_pdf_cmd_line(0,25,595,25,$green,2.5);
    $footerY=62;
    $c.=finance_pdf_cmd_line(38,$footerY+22,557,$footerY+22,'0.85 0.89 0.92',0.8);
    $c.=finance_pdf_cmd_text(38,$footerY+5,'Cotativa - Tecnologia para Negocios',8.4,'F2','0.22 0.31 0.40');
    $c.=finance_pdf_cmd_text(38,$footerY-10,'Documento financeiro emitido pelo sistema Cotativa. Nao substitui Nota Fiscal de Servicos (NFS-e).',7.4,'F1','0.48 0.55 0.62');
    $c.=finance_pdf_cmd_text(470,$footerY+5,$number,7.8,'F2','0.48 0.55 0.62');

    $objects=array();
    $objects[1]='<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2]='<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
    $objects[4]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[5]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    $objects[6]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';

    $imageObject=0;
    $contentObject=7;
    if($logo){
        $imageObject=7;
        $contentObject=8;
        $objects[$imageObject]='<< /Type /XObject /Subtype /Image /Width '.(int)$logo['width'].' /Height '.(int)$logo['height'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($logo['bytes'])." >>\nstream\n".$logo['bytes']."\nendstream";
    }

    $resources='<< /Font << /F1 4 0 R /F2 5 0 R /F3 6 0 R >>';
    if($imageObject) $resources.=' /XObject << /Im1 '.$imageObject.' 0 R >>';
    $resources.=' >>';

    $objects[3]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources '.$resources.' /Contents '.$contentObject.' 0 R >>';
    $objects[$contentObject]='<< /Length '.strlen($c)." >>\nstream\n".$c."endstream";

    ksort($objects,SORT_NUMERIC);
    $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets=array(0);
    $max=max(array_keys($objects));
    for($i=1;$i<=$max;$i++){
        if(!isset($objects[$i])) continue;
        $offsets[$i]=strlen($pdf);
        $pdf.=$i." 0 obj\n".$objects[$i]."\nendobj\n";
    }
    $xref=strlen($pdf);
    $pdf.="xref\n0 ".($max+1)."\n";
    $pdf.="0000000000 65535 f \n";
    for($i=1;$i<=$max;$i++){
        $off=$offsets[$i] ?? 0;
        $pdf.=sprintf('%010d 00000 n ',$off)."\n";
    }
    $pdf.="trailer\n<< /Size ".($max+1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    return $pdf;
}
