<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit(0); }

$pdo = new PDO(
    'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
    'u339515146_demoimmobilier',
    'Demo_Immobilier01@!',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$input = json_decode(file_get_contents('php://input'), true);
$matricule = trim($input['matricule'] ?? $input['locataire'] ?? '');
$motif = trim($input['motif'] ?? '');
$date_preavis_input = trim($input['date_preavis'] ?? '');

if (!$matricule) {
    echo json_encode(['success' => false, 'message' => 'Matricule manquant']);
    exit;
}
if (mb_strlen($motif) < 10) {
    echo json_encode(['success' => false, 'message' => 'Motif minimum 10 caractères']);
    exit;
}

// Validation date
if ($date_preavis_input) {
    $d = DateTime::createFromFormat('Y-m-d', $date_preavis_input);
    if (!$d || $d->format('Y-m-d') !== $date_preavis_input) {
        echo json_encode(['success' => false, 'message' => 'Date invalide (YYYY-MM-DD)']);
        exit;
    }
    $date_preavis = $date_preavis_input;
} else {
    $date_preavis = date('Y-m-d');
}

try {
    // Chercher le préavis le plus récent du locataire
    $check = $pdo->prepare("SELECT * FROM preavis WHERE locataire = ? ORDER BY date_preavis DESC LIMIT 1");
    $check->execute([$matricule]);
    $row = $check->fetch();

    $etat = 'Actif';

    if ($row) {
        if ($row['etat'] === 'Actif') {
            echo json_encode(['success' => false, 'message' => 'Vous avez déjà un préavis actif du ' . $row['date_preavis']]);
            exit;
        }

        // MODIFICATION du préavis existant
        $stmt = $pdo->prepare("UPDATE preavis SET motif = ?, date_preavis = ?, etat = ? WHERE id_preavis = ?");
        $stmt->execute([$motif, $date_preavis, $etat, $row['id_preavis']]);

        echo json_encode([
            'success' => true,
            'message' => 'Préavis activé',
            'id_preavis' => $row['id_preavis'],
            'action' => 'update',
            'date_preavis' => $date_preavis
        ]);

    } else {
        // Si aucun préavis n'existe (cas rare), on en crée un
        $id_preavis = 'PRE-' . strtoupper(uniqid());
        $stmt = $pdo->prepare("INSERT INTO preavis (id_preavis, id_contrat, local, locataire, date_preavis, motif, etat) VALUES (?, '', '', ?, ?, ?, ?)");
        $stmt->execute([$id_preavis, $matricule, $date_preavis, $motif, $etat]);

        echo json_encode([
            'success' => true,
            'message' => 'Préavis activé',
            'id_preavis' => $id_preavis,
            'action' => 'insert',
            'date_preavis' => $date_preavis
        ]);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}