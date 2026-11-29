<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;

$pdo = new PDO(
    'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
    'u339515146_demoimmobilier',
    'Demo_Immobilier01@!',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;

$id = $input['id']?? '';
$locataire = $input['locataire']?? $input['matricule']?? '';

try {
    if ($id) {
        $pdo->prepare("UPDATE notifications_app SET statut='lu' WHERE id=:id")->execute([':id'=>$id]);
    } elseif ($locataire) {
        $pdo->prepare("UPDATE notifications_app SET statut='lu' WHERE locataire=:loc AND statut='non_lu'")->execute([':loc'=>$locataire]);
    }
    echo json_encode(["success"=>true]);
} catch(Exception $e) {
    echo json_encode(["success"=>false, "message"=>$e->getMessage()]);
}