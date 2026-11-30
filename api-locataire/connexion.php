<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

// Gérer la pré-requête OPTIONS (important pour React Native)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $conn = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $data = json_decode(file_get_contents("php://input"), true);
    if (!$data) $data = $_POST;

    $tel = trim($data['telephone'] ?? '');
    $mdp = trim($data['mdp'] ?? '');

    // Validation
    if (empty($tel) || empty($mdp)) {
        echo json_encode(["success" => false, "message" => "Téléphone et mot de passe requis"], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Requête avec bindParam
    $stmt = $conn->prepare("SELECT * FROM locataire WHERE telephone = :tel AND mdp = :mdp LIMIT 1");
    $stmt->bindParam(":tel", $tel);
    $stmt->bindParam(":mdp", $mdp);
    $stmt->execute();

    $row = $stmt->fetch();

    if ($row) {
        // Vérifie si le locataire est actif (optionnel)
        // if (isset($row['etat']) && strtolower($row['etat']) !== 'actif' && $row['etat'] !== '1') {
        //     echo json_encode(["success" => false, "message" => "Compte inactif, contactez le gérant"], JSON_UNESCAPED_UNICODE);
        //     exit;
        // }

        echo json_encode([
            "success" => true, 
            "message" => "Connexion réussie",
            "locataire" => $row
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(["success" => false, "message" => "Téléphone ou mot de passe incorrect"], JSON_UNESCAPED_UNICODE);
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false, 
        "message" => "Erreur serveur",
        "error" => $e->getMessage() // enlève en prod
    ], JSON_UNESCAPED_UNICODE);
}