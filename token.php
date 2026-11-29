<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200); exit;
}

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $input = json_decode(file_get_contents("php://input"), true);
    $matricule = $input['matricule']?? $_POST['matricule']?? $_GET['matricule']?? '';
    $token = $input['token']?? $_POST['token']?? $_GET['token']?? $input['tokens']?? '';

    if (empty($matricule) || empty($token)) {
        echo json_encode(["success" => false, "message" => "matricule et token requis"]);
        exit;
    }

    // Nettoyage token
    $token = trim($token);

    // 1. Vérifier si ce TOKEN existe déjà
    $stmt = $pdo->prepare("SELECT * FROM push_token WHERE tokens = :tok LIMIT 1");
    $stmt->execute([':tok' => $token]);
    $byToken = $stmt->fetch();

    // 2. Vérifier si ce LOCATAIRE a déjà un token
    $stmt = $pdo->prepare("SELECT * FROM push_token WHERE locataire = :mat LIMIT 1");
    $stmt->execute([':mat' => $matricule]);
    $byLocataire = $stmt->fetch();

    $now = date('Y-m-d H:i:s');

    if ($byToken) {
        // Le token existe déjà -> on met à jour le locataire et la date
        $sql = "UPDATE push_token SET locataire = :mat, date = :d WHERE tokens = :tok";
        $pdo->prepare($sql)->execute([':mat' => $matricule, ':d' => $now, ':tok' => $token]);
        echo json_encode(["success" => true, "action" => "updated_by_token", "message" => "Token réassigné au locataire"]);

    } elseif ($byLocataire) {
        // Le locataire existe déjà mais avec un autre token -> on met à jour le token
        $sql = "UPDATE push_token SET tokens = :tok, date = :d WHERE locataire = :mat";
        $pdo->prepare($sql)->execute([':tok' => $token, ':d' => $now, ':mat' => $matricule]);
        echo json_encode(["success" => true, "action" => "updated_by_locataire", "message" => "Token mis à jour"]);

    } else {
        // Nouveau -> INSERT
        $token_id = 'TOK'.date("YmdHis"); // ou matricule. time()
        $sql = "INSERT INTO push_token (token_id, locataire, tokens, date) VALUES (:id, :mat, :tok, :d)";
        $pdo->prepare($sql)->execute([':id' => $token_id, ':mat' => $matricule, ':tok' => $token, ':d' => $now]);
        echo json_encode(["success" => true, "action" => "inserted", "message" => "Token enregistré"]);
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Erreur serveur", "error" => $e->getMessage()]);
}