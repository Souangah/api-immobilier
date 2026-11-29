<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");

$pdo = new PDO(
    'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
    'u339515146_demoimmobilier',
    'Demo_Immobilier01@!',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$sql = "
    SELECT l.numero, l.locataire, l.mois, l.annee, l.montant, l.avance, l.reste, l.etat, l.date_echeance,
           loc.nom_prenom, pt.tokens
    FROM loyer l
    JOIN locataire loc ON l.locataire = loc.matricule
    JOIN push_token pt ON pt.locataire = loc.matricule
    WHERE pt.tokens IS NOT NULL AND pt.tokens != ''
    AND l.reste > 0
    AND (
        (l.etat LIKE '%retard%')
        OR (l.etat LIKE '%partiel%')
        OR (l.etat LIKE '%attente%' AND l.date_echeance BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 5 DAY))
        OR (l.date_echeance <= CURDATE() AND l.reste > 0)
    )
    GROUP BY l.numero
";
$stmt = $pdo->query($sql);
$alertes = $stmt->fetchAll();

$messages = [];
$today = new DateTime(date('Y-m-d'));
$saved = 0;

foreach ($alertes as $a) {
    $etat = strtolower(trim($a['etat']));
    $echeance = new DateTime(date('Y-m-d', strtotime($a['date_echeance'])));
    $diff = $today->diff($echeance);
    $joursRestants = (int)$diff->format('%r%a');
    $joursRetard = $joursRestants < 0 ? abs($joursRestants) : 0;

    $type_notif = '';
    if (strpos($etat, 'retard') !== false || $joursRestants < 0) {
        $title = "Loyer en retard 🚨";
        $body = "Bonjour {$a['nom_prenom']}, votre loyer de {$a['mois']} {$a['annee']} (".number_format($a['montant'],0,',',' ')." FCFA) est en retard de {$joursRetard} j. Reste: ".number_format($a['reste'],0,',',' ')." FCFA. Échéance: {$a['date_echeance']}";
        $type_notif = 'loyer_retard';
    
    } elseif (strpos($etat, 'partiel') !== false) {
        $title = "Paiement partiel à compléter ⚠";
        $body = "Bonjour {$a['nom_prenom']}, vous avez payé ".number_format($a['avance'],0,',',' ')." FCFA sur ".number_format($a['montant'],0,',',' ')." FCFA pour {$a['mois']} {$a['annee']}. Reste: ".number_format($a['reste'],0,',',' ')." FCFA. Échéance: {$a['date_echeance']}";
        $type_notif = 'loyer_partiel';

    } elseif (strpos($etat, 'attente') !== false) {
        if ($joursRestants == 0) {
            $title = "Échéance aujourd'hui 📅";
            $body = "Bonjour {$a['nom_prenom']}, votre loyer de {$a['mois']} {$a['annee']} (".number_format($a['montant'],0,',',' ')." FCFA) est à payer aujourd'hui ({$a['date_echeance']}).";
        } elseif ($joursRestants == 1) {
            $title = "Échéance demain 📅";
            $body = "Bonjour {$a['nom_prenom']}, rappel: votre loyer de {$a['mois']} {$a['annee']} (".number_format($a['montant'],0,',',' ')." FCFA) arrive à échéance demain {$a['date_echeance']}.";
        } else {
            $title = "Échéance proche 📅";
            $body = "Bonjour {$a['nom_prenom']}, votre loyer de {$a['mois']} {$a['annee']} (".number_format($a['montant'],0,',',' ')." FCFA) arrive à échéance dans {$joursRestants} jours, le {$a['date_echeance']}.";
        }
        $type_notif = 'loyer_a_venir';
    } else {
        continue;
    }

    // ===== ENREGISTRE TOUJOURS DANS notifications_app =====
    $id = 'notif' . time() . '_' . $a['numero'] . '_' . mt_rand(1000,9999);
    $msgBDD = $body . " [Ref: {$a['numero']}]";
    $pdo->prepare("INSERT INTO notifications_app (id, locataire, type, titre, message, date, statut) VALUES (:id, :loc, :type, :titre, :msg, NOW(), 'non_lu')")
        ->execute([
            ':id'=>$id,
            ':loc'=>$a['locataire'],
            ':type'=>$type_notif,
            ':titre'=>$title,
            ':msg'=>$msgBDD
        ]);
    $saved++;

    // ===== PUSH =====
    $to = trim($a['tokens']);
    $decoded = json_decode($to, true);
    $pushData = ['loyer_numero' => $a['numero'], 'type' => $type_notif, 'jours_restants' => $joursRestants, 'jours_retard' => $joursRetard];
    
    if (is_array($decoded)) {
        foreach($decoded as $singleToken) {
            $messages[] = [
                'to' => $singleToken,
                'sound' => 'default',
                'priority' => 'high',
                'title' => $title,
                'body' => $body,
                'data' => $pushData
            ];
        }
    } else {
        $messages[] = [
            'to' => $to,
            'sound' => 'default',
            'priority' => 'high',
            'title' => $title,
            'body' => $body,
            'data' => $pushData
        ];
    }
}

if (!empty($messages)) {
    $ch = curl_init('https://exp.host/--/api/v2/push/send');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Accept: application/json', 'Accept-encoding: gzip, deflate']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($messages));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    echo json_encode([
        "success" => true, 
        "sent" => count($messages), 
        "saved_in_db" => $saved,
        "http_code" => $httpCode,
        "expo_response" => json_decode($response, true)
    ], JSON_UNESCAPED_UNICODE);
} else {
    echo json_encode(["success" => true, "sent" => 0, "saved_in_db"=>0, "message" => "Aucune alerte"], JSON_UNESCAPED_UNICODE);
}