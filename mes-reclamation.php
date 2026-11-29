<?php
ob_start();
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Accept");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { ob_end_clean(); exit(0); }
ini_set('display_errors',0); error_reporting(0);

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
} catch(Exception $e){ ob_end_clean(); echo json_encode(["success"=>false,"message"=>"DB error"]); exit; }

// -------- GET : liste des réclamations --------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $matricule = $_GET['matricule']?? '';
    $etat = $_GET['etat']?? ''; // optionnel: En attente / En cours / Cloturé

    if (!$matricule) {
        ob_end_clean();
        echo json_encode(["success"=>false,"message"=>"matricule manquant"]);
        exit;
    }

    if ($etat) {
        $stmt = $pdo->prepare("SELECT * FROM nouvelle_reclamation WHERE locataire = :mat AND etat = :etat ORDER BY date_reclamation DESC, heure_reclamation DESC");
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->bindParam(':etat', $etat, PDO::PARAM_STR);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM nouvelle_reclamation WHERE locataire = :mat ORDER BY date_reclamation DESC, heure_reclamation DESC");
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // compteurs
    $c1 = $pdo->prepare("SELECT COUNT(*) as c FROM nouvelle_reclamation WHERE locataire = :m AND etat = 'En attente'");
    $c1->bindParam(':m', $matricule, PDO::PARAM_STR); $c1->execute(); $attente = $c1->fetch()['c'];
    $c2 = $pdo->prepare("SELECT COUNT(*) as c FROM nouvelle_reclamation WHERE locataire = :m AND etat = 'En cours'");
    $c2->bindParam(':m', $matricule, PDO::PARAM_STR); $c2->execute(); $encours = $c2->fetch()['c'];
    $c3 = $pdo->prepare("SELECT COUNT(*) as c FROM nouvelle_reclamation WHERE locataire = :m AND etat IN ('Cloturé','Clôturé','Cloture')");
    $c3->bindParam(':m', $matricule, PDO::PARAM_STR); $c3->execute(); $clot = $c3->fetch()['c'];

    ob_end_clean();
    echo json_encode([
        "success"=>true,
        "reclamations"=>$rows,
        "counts"=>["En attente"=>$attente,"En cours"=>$encours,"Cloturé"=>$clot]
    ]);
    exit;
}

// -------- POST : création --------
try {
    $input = json_decode(file_get_contents("php://input"), true);
    $matricule = trim($input['matricule']?? '');
    $titre = trim($input['titre']?? '');
    $objet = trim($input['objet']?? '');

    if (!$matricule ||!$titre ||!$objet) throw new Exception("Champs obligatoires");
    if (mb_strlen($objet) < 10) throw new Exception("Objet minimum 10 caractères");

    // contrat / local / mandat (mandat = numero du mandat du local)
    $stmt = $pdo->prepare("SELECT c.numero as contrat_num, c.local as local_code, l.mandat as mandat_num FROM contrat c JOIN local l ON l.code = c.local WHERE c.locataire = :mat AND c.etat = 'En cours' LIMIT 1");
    $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
    $stmt->execute();
    $info = $stmt->fetch();

    if (!$info) {
        $stmt = $pdo->prepare("SELECT numero as contrat_num, local as local_code FROM contrat WHERE locataire = :mat ORDER BY date_entree DESC LIMIT 1");
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->execute();
        $info = $stmt->fetch();
        if ($info) {
            $q = $pdo->prepare("SELECT mandat as mandat_num FROM local WHERE code = :c LIMIT 1");
            $q->bindParam(':c', $info['local_code'], PDO::PARAM_STR);
            $q->execute();
            $info['mandat_num'] = $q->fetch()['mandat_num']?? '';
        }
    }

    if (!$info) throw new Exception("Contrat non trouvé");

    $contrat_num = $info['contrat_num'];
    $local_code = $info['local_code'];
    $mandat_num = $info['mandat_num']?? '';

    // id 4 chiffres unique
    $maxTry = 0;
    do {
        $id = str_pad(mt_rand(1000,9999),4,'0',STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT reclamation_id FROM nouvelle_reclamation WHERE reclamation_id = :id LIMIT 1");
        $chk->bindParam(':id', $id, PDO::PARAM_STR); $chk->execute();
        $exists = $chk->fetch();
        $maxTry++;
    } while ($exists && $maxTry < 10);

    if ($exists) {
        $m = $pdo->query("SELECT MAX(CAST(reclamation_id AS UNSIGNED)) as mx FROM nouvelle_reclamation WHERE reclamation_id REGEXP '^[0-9]{4}$'")->fetch();
        $id = str_pad(intval($m['mx']??1000)+1,4,'0',STR_PAD_LEFT);
    }

    // ordre 001
    $mxOrdre = $pdo->query("SELECT MAX(CAST(ordre AS UNSIGNED)) as mx FROM nouvelle_reclamation")->fetch();
    $ordre = str_pad(intval($mxOrdre['mx']??0)+1,3,'0',STR_PAD_LEFT);

    $date = date('Y-m-d');
    $heure = date('H:i:s');

    $pdo->prepare("INSERT INTO nouvelle_reclamation (reclamation_id, ordre, cilble, mandant, mandat, locataire, contrat, local, titre, objet, date_reclamation, heure_reclamation, saisir_par, etat) VALUES (:id,:ordre,'locataire',:mandant,:mandat,:loc,:contrat,:local,:titre,:objet,:d,:h,:loc,'En attente')")
        ->execute([
            ':id'=>$id, ':ordre'=>$ordre, ':mandant'=>$mandat_num, ':mandat'=>$mandat_num,
            ':loc'=>$matricule, ':contrat'=>$contrat_num, ':local'=>$local_code,
            ':titre'=>$titre, ':objet'=>$objet, ':d'=>$date, ':h'=>$heure
        ]);

    ob_end_clean();
    echo json_encode(["success"=>true,"reclamation_id"=>$id,"ordre"=>$ordre,"mandat"=>$mandat_num]);

} catch(Exception $e){
    ob_end_clean();
    echo json_encode(["success"=>false,"message"=>$e->getMessage()]);
}