<?php
declare(strict_types=1);
require __DIR__.'/../admin/app/pavibem_diarias.php';
require __DIR__.'/../admin/app/pavibem_calendar.php';
require __DIR__.'/../admin/app/pavibem_imports.php';
require __DIR__.'/../admin/app/pavibem_duplicates.php';
require __DIR__.'/../admin/app/pavibem_automerge.php';
require __DIR__.'/../admin/app/pavibem_review_assist.php';

class PavReviewPdo extends PDO {
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        $query=str_replace(' FOR UPDATE','',$query);
        $query=str_replace('NOW()','CURRENT_TIMESTAMP',$query);
        return parent::prepare($query,$options);
    }
}
function adm_db(): PDO {
    static $db;
    if($db)return $db;
    $db=new PavReviewPdo('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    foreach([
        "CREATE TABLE pavibem_projects(id INTEGER PRIMARY KEY,name TEXT)",
        "CREATE TABLE pavibem_imports(id INTEGER PRIMARY KEY,project_id INTEGER,reference_month TEXT,
            status TEXT,ai_json TEXT,ai_error TEXT)",
        "CREATE TABLE pavibem_periods(project_id INTEGER,reference_month TEXT,period_start TEXT,period_end TEXT)",
        "CREATE TABLE pavibem_closings(id INTEGER PRIMARY KEY,project_id INTEGER,
            period_start TEXT,period_end TEXT,status TEXT)",
        "CREATE TABLE pavibem_days(id INTEGER PRIMARY KEY,project_id INTEGER,worker_id INTEGER,
            work_date TEXT,day_type TEXT,fraction REAL,extra_hours REAL)"
    ] as $sql)$db->exec($sql);
    $db->exec("INSERT INTO pavibem_projects VALUES(1,'Obra teste')");
    $db->exec("INSERT INTO pavibem_periods VALUES(1,'2026-11-01','2026-10-01','2026-11-04')");
    $db->exec("INSERT INTO pavibem_imports VALUES(12,1,'2026-11-01','analyzed','{}',NULL)");
    $db->exec("INSERT INTO pavibem_days VALUES(1,1,5,'2026-10-01','normal',1,0)");
    return $db;
}
function adm_user(): ?array {return ['id'=>1,'role'=>'admin'];}
$GLOBALS['audit_rows']=[];
function adm_audit(string $name,string $type,string $id,array $extra=[]): void {
    $GLOBALS['audit_rows'][]=['event'=>$name,'id'=>$id,'extra'=>$extra];
}
function review_check(bool $ok,string $why):void {
    if(!$ok)throw new RuntimeException($why);
}
$holiday=['date'=>'2026-10-12','day_type'=>'holiday','fraction'=>1,
    'extra_hours'=>0,'extra_hour_rate'=>null,'note'=>'OK'];
$holidayRepeat=$holiday;
$holidayRepeat['note']='100%';
$absence=['date'=>'2026-10-10','day_type'=>'absence','fraction'=>1,'extra_hours'=>0];
$exact=pav_review_unique_days([$holiday,$holiday,$absence],'2026-10-01','2026-11-04');
review_check(count($exact['days'])===2,'Uma data não pode entrar duas vezes');
review_check($exact['removed_duplicates']===1 &&
    $exact['conflicting_duplicates']===0,'Repetição idêntica deve ser reduzida');
review_check($exact['days'][0]['day_type']==='holiday','12/10 deve continuar feriado');
review_check((float)$exact['days'][1]['fraction']===0.0,'FALTA não pode gerar diária');
$conflict=pav_review_unique_days([$holiday,$holidayRepeat],'2026-10-01','2026-11-04');
review_check(count($conflict['days'])===1,'Feriado não pode aparecer duas vezes');
review_check($conflict['conflicting_duplicates']===1,'Observações diferentes requerem aviso');
$hours=$holiday;
$hours['extra_hours']=3;
$conflict=pav_review_unique_days([$holiday,$hours],'2026-10-01','2026-11-04');
review_check($conflict['conflicting_duplicates']===1,'Horas extras divergentes precisam de aviso');
review_check((float)$conflict['days'][0]['extra_hours']===0.0,
    'Não somar horas extras de duplicatas');
$draft=['days'=>[$holiday,$holidayRepeat,$absence],'name'=>'José Francisco'];
$before=json_encode([
  adm_db()->query('SELECT * FROM pavibem_imports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
  adm_db()->query('SELECT * FROM pavibem_days ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
]);
$result=pav_review_assist(12,1,'2026-11',$draft,
    static function(array $import,array $current,string $start,string $end):array {
        return ['days'=>[
            ['date'=>'12/10/2026','day_type'=>'holiday','fraction'=>1,'extra_hours'=>0,'note'=>'OK']
        ], 'uncertainties'=>['Confirmar presença indicada apenas por OK']];
    });
review_check($result['source']==='gemini' && $result['saved']===false,
    'A sugestão não pode ser confundida com aprovação');
review_check($result['removed_duplicates']>=1 &&
    count($result['days'])===1,'Uma releitura independente não deve copiar automaticamente datas não confirmadas');
review_check(count($result['warnings'])>=2,'Conflito e dado não confirmado precisam de aviso');
review_check($result['days'][0]['date']==='2026-10-12','Data AI em formato BR não normalizada');
review_check(implode(' ', $result['warnings'])!=='' &&
    str_contains(implode(' ', $result['warnings']),'2026-10-10'),
    'Data que a IA não confirmou precisa constar no aviso, sem voltar à tabela');

// Caso real: seis campos exibindo o placeholder cinza "2026-10-10",
// mas nenhum valor de data foi efetivamente extraído da fotografia.
$unreadableDraft=['name'=>'Funcionário de teste','days'=>array_fill(0,6,[
    'date'=>'','day_type'=>'normal','fraction'=>1,'extra_hours'=>0
])];
$reconstructed=pav_review_assist(12,1,'2026-11',$unreadableDraft,
    static function(array $import,array $current,string $start,string $end):array {
        return ['days'=>[
            ['date'=>'2026-10-28','day_type'=>'normal','fraction'=>1,'extra_hours'=>0,'note'=>'Presença identificada'],
            ['date'=>'2026-10-29','day_type'=>'normal','fraction'=>1,'extra_hours'=>0,'note'=>'Presença identificada'],
            ['date'=>'2026-10-30','day_type'=>'normal','fraction'=>1,'extra_hours'=>0,'note'=>'Presença identificada'],
            ['date'=>'2026-10-31','day_type'=>'normal','fraction'=>1,'extra_hours'=>0,'note'=>'Presença identificada'],
            ['date'=>'2026-11-01','day_type'=>'sunday','fraction'=>1,'extra_hours'=>0,'note'=>'Presença identificada'],
            ['date'=>'2026-11-02','day_type'=>'holiday','fraction'=>1,'extra_hours'=>0,'note'=>'Presença identificada'],
            ['date'=>'2026-11-02','day_type'=>'holiday','fraction'=>1,'extra_hours'=>0,'note'=>'Marca duplicada no texto']
        ],'uncertainties'=>['Resumo de horas extras sem indicação de data específica']];
    });
review_check($reconstructed['source']==='gemini',
    'A nova leitura deveria prevalecer sobre os campos vazios');
review_check($reconstructed['original_rows']===6 &&
    count($reconstructed['days'])===6, 'As datas confirmadas precisam substituir os seis campos vazios');
review_check(count(array_unique(array_column($reconstructed['days'],'date')))===6,
    'Jamais repetir a data de feriado dentro da proposta');
review_check($reconstructed['days'][4]['day_type']==='sunday',
    'O primeiro dia de novembro deve ser tratado como domingo');
review_check($reconstructed['days'][5]['day_type']==='holiday',
    '02 de novembro deve continuar feriado');
review_check(!in_array('2026-10-10',array_column($reconstructed['days'],'date'),true),
    'A data fictícia do placeholder não pode aparecer na proposta');
review_check(str_contains(implode(' ',$reconstructed['warnings']),'horas extras'),
    'Horas extras sem data clara devem ficar como observação, não ser distribuídas');
$bad=pav_review_unique_days([
    ['date'=>'','day_type'=>'normal','fraction'=>1,'extra_hours'=>0],
    ['date'=>'2026-10-29','day_type'=>'normal','fraction'=>1,'extra_hours'=>0]
],'2026-10-01','2026-11-04',false);
review_check(count($bad['days'])===1&&$bad['invalid_dates']===1,
    'Linhas sem data não podem voltar a ser sugeridas como diárias');

$after=json_encode([
  adm_db()->query('SELECT * FROM pavibem_imports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
  adm_db()->query('SELECT * FROM pavibem_days ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
]);
review_check($before===$after,'Assistente não pode gravar nada antes de salvar');
review_check((string)adm_db()->query('SELECT status FROM pavibem_imports WHERE id=12')->fetchColumn()==='analyzed',
    'Ficou aprovada antes da confirmação');
try{
    pav_review_assist(12,2,'2026-11',$draft,static fn()=>[]);
    throw new RuntimeException('Projeto incorreto foi aceito');
}catch(RuntimeException $error){
    review_check(str_contains($error->getMessage(),'obra'),
        'Proteção de obra retornou erro inesperado');
}
echo "Pavibem correction assistant: 12/10 single holiday, FALTA, conflicting overtime and no database writes OK\n";
