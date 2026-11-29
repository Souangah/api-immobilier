<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");

$pdo = new PDO(
    'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
    'u339515146_demoimmobilier',
    'Demo_Immobilier01@!',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$matricule = trim($_GET['matricule']?? $_GET['locataire']?? '');
if (!$matricule) {
    echo json_encode(["success"=>false, "message"=>"matricule manquant"]);
    exit;
}

try {
    // Toutes les notifs
    $stmt = $pdo->prepare("SELECT * FROM notifications_app WHERE locataire = :mat ORDER BY date DESC LIMIT 100");
    $stmt->execute([':mat'=>$matricule]);
    $notifs = $stmt->fetchAll();

    // Compteur pour l'icône du Header
    $stmt2 = $pdo->prepare("SELECT COUNT(*) as cnt FROM notifications_app WHERE locataire = :mat AND statut = 'non_lu'");
    $stmt2->execute([':mat'=>$matricule]);
    $count = (int)$stmt2->fetch()['cnt'];

    echo json_encode([
        "success"=>true,
        "count"=>$count,
        "notifications"=>$notifs
    ], JSON_UNESCAPED_UNICODE);

} catch(Exception $e) {
    echo json_encode(["success"=>false, "message"=>$e->getMessage()]);
}