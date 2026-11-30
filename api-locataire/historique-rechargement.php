<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') { exit; }

$matricule = trim($_GET['matricule'] ?? '');

if (!$matricule) {
    echo json_encode(["success" => false, "message" => "Matricule manquant"]);
    exit;
}

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    // Récupère l'historique du locataire
    $stmt = $pdo->prepare("
        SELECT rechargement_id, locataire, montant, mode_reglement, date, heure, etat 
        FROM rechagement 
        WHERE locataire = :mat 
        ORDER BY date DESC, heure DESC
    ");
    $stmt->bindParam(":mat", $matricule, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $data = [];
    foreach ($rows as $r) {
        // Format date comme ton frontend attend
        $dateHeure = $r['date'];
        if (!empty($r['heure'])) {
            $dateHeure .= " à " . substr($r['heure'], 0, 5);
        }

        $data[] = [
            "id" => $r['rechargement_id'],
            "reference" => $r['rechargement_id'],
            "methode" => ucfirst($r['mode_reglement']), // wave -> Wave
            "montant" => $r['montant'],
            "statut" => $r['etat'], // en attente, paye, echec
            "date_rechargement" => $dateHeure,
            "created_at" => $r['date'] . " " . $r['heure'],
            // champs bruts pour debug si besoin
            "mode_reglement" => $r['mode_reglement'],
            "etat" => $r['etat']
        ];
    }

    echo json_encode([
        "success" => true,
        "data" => $data,
        "count" => count($data)
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    echo json_encode([
        "success" => false,
        "message" => $e->getMessage()
    ]);
}