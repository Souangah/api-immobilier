<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');

$numero = trim($_GET['numero'] ?? '');
if (!$numero) {
    echo json_encode(['success' => false, 'message' => 'Numéro manquant']);
    exit;
}

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );

    $req = $pdo->prepare("
        SELECT p.id_paiement, p.montant, p.etat, p.mode_reglement, p.date_paiement, p.id_loyer,
               l.mois, l.annee, l.montant as loyer_montant, l.reste, l.avance,
               loc.nom_prenom, loc.telephone
        FROM paiement p
        LEFT JOIN loyer l ON l.numero = p.id_loyer
        LEFT JOIN locataire loc ON loc.matricule = p.nom_prenom
        WHERE p.id_paiement = :numero LIMIT 1
    ");
    $req->bindParam(":numero", $numero);
    $req->execute();
    $data = $req->fetch();

    if (!$data) {
        echo json_encode(['success' => false, 'message' => 'Paiement introuvable']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'paiement' => $data
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}