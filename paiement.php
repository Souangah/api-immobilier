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
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;

$matricule = trim($input['matricule']?? '');
$id_loyer = trim($input['id_loyer']?? '');
$montantPaye = floatval($input['montant']?? 0);

if (!$matricule ||!$id_loyer || $montantPaye < 5) {
    echo json_encode(["success"=>false, "message"=>"Montant minimum 5 FCFA"], JSON_UNESCAPED_UNICODE);
    exit;
}

// FONCTION ENVOI + ENREGISTREMENT NOTIFICATION
function sendPushAndSave($pdo, $matricule, $type, $title, $body, $dataExtra = []) {
    try {
        $id_notif = 'notif'.date('YmdHis').''.uniqid();
        $date = date('Y-m-d H:i:s');
        $statut = 'non_lu';

        $reqNotif = $pdo->prepare("INSERT INTO notifications_app (id, locataire, type, titre, message, date, statut) VALUES (:id, :loc, :type, :titre, :msg, :date, :statut)");
        $reqNotif->execute([
            ':id' => $id_notif,
            ':loc' => $matricule,
            ':type' => $type,
            ':titre' => $title,
            ':msg' => $body,
            ':date' => $date,
            ':statut' => $statut
        ]);

        $reqToken = $pdo->prepare("SELECT tokens FROM push_token WHERE locataire=:locataire LIMIT 1");
        $reqToken->bindParam(":locataire", $matricule, PDO::PARAM_STR);
        $reqToken->execute();
        $tokenRow = $reqToken->fetch();
        if (!$tokenRow || empty($tokenRow['tokens'])) return $id_notif;

        $to = trim($tokenRow['tokens']);
        $message = [
            'to' => $to,
            'sound' => 'default',
            'priority' => 'high',
            'title' => $title,
            'body' => $body,
            'data' => array_merge(['matricule'=>$matricule, 'id_notif'=>$id_notif], $dataExtra),
            'badge' => 1,
            'channelId' => 'default'
        ];

        $ch = curl_init('https://exp.host/--/api/v2/push/send');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($message),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10
        ]);
        curl_exec($ch);
        curl_close($ch);

        return $id_notif;

    } catch(Exception $e) {
        error_log("Notif error: ".$e->getMessage());
        return null;
    }
}

try {
    // 1. Vérifier solde locataire
    $reqLoc = $pdo->prepare("SELECT solde_compte FROM locataire WHERE matricule=:mat LIMIT 1");
    $reqLoc->bindParam(":mat", $matricule, PDO::PARAM_STR);
    $reqLoc->execute();
    $loc = $reqLoc->fetch();
    if (!$loc) {
        echo json_encode(["success"=>false, "message"=>"Locataire introuvable"]);
        exit;
    }
    $solde = floatval($loc['solde_compte']?? 0);
    if ($solde < $montantPaye) {
        sendPushAndSave($pdo, $matricule,
            'solde_insuffisant',
            "Solde insuffisant ❌",
            "Tentative de paiement de ".number_format($montantPaye,0,',',' ')." FCFA échouée. Votre solde est de ".number_format($solde,0,',',' ')." FCFA. Veuillez recharger votre compte.",
            ['type'=>'solde_insuffisant', 'montant_demande'=>$montantPaye, 'solde_actuel'=>$solde]
        );

        echo json_encode([
            "success"=>false,
            "message"=>"Solde insuffisant. Votre solde: ".number_format($solde,0,',',' ')." FCFA",
            "solde"=>$solde
        ]);
        exit;
    }

    // 2. Vérifier loyer
    $stmt = $pdo->prepare("SELECT * FROM loyer WHERE numero=:num LIMIT 1");
    $stmt->bindParam(":num", $id_loyer, PDO::PARAM_STR);
    $stmt->execute();
    $loyer = $stmt->fetch();
    if (!$loyer) {
        echo json_encode(["success"=>false, "message"=>"Loyer introuvable"]);
        exit;
    }

    // 3. Vérifier ordre chronologique - CORRIGÉ avec tes statuts
    // En attente, En retard, partiel, Payer
    // On bloque SEULEMENT sur En retard ou partiel
    $sqlAvant = "SELECT COUNT(*) as cnt FROM loyer WHERE locataire=:mat AND date_echeance < :date_e AND reste > 0 AND LOWER(etat) IN ('en retard', 'partiel') AND numero != :num";

    $colContrat = null;
    $valContrat = null;
    if (!empty($loyer['contrat'])) {
        $colContrat = 'contrat';
        $valContrat = $loyer['contrat'];
    } elseif (!empty($loyer['local'])) {
        $colContrat = 'local';
        $valContrat = $loyer['local'];
    } elseif (!empty($loyer['numero_contrat'])) {
        $colContrat = 'numero_contrat';
        $valContrat = $loyer['numero_contrat'];
    }

    if ($colContrat) {
        $sqlAvant .= " AND $colContrat = :contrat";
    }

    $reqAvant = $pdo->prepare($sqlAvant);
    $reqAvant->bindParam(":mat", $matricule, PDO::PARAM_STR);
    $reqAvant->bindParam(":date_e", $loyer['date_echeance'], PDO::PARAM_STR);
    $reqAvant->bindParam(":num", $id_loyer, PDO::PARAM_STR);
    if ($colContrat) {
        $reqAvant->bindParam(":contrat", $valContrat, PDO::PARAM_STR);
    }
    $reqAvant->execute();
    if ($reqAvant->fetch()['cnt'] > 0) {
        echo json_encode(["success"=>false, "message"=>"Veuillez d'abord régler les loyers précédents"]);
        exit;
    }

    $reste = floatval($loyer['reste'] > 0 ? $loyer['reste'] : $loyer['montant'] - $loyer['avance']);
    if ($montantPaye > $reste) {
        echo json_encode(["success"=>false, "message"=>"Montant supérieur au reste à payer: ".number_format($reste,0,',',' ')." FCFA"]);
        exit;
    }

    $pdo->beginTransaction();

    // 4. Débiter le compte locataire
    $nouveauSolde = $solde - $montantPaye;
    $updLoc = $pdo->prepare("UPDATE locataire SET solde_compte=:solde WHERE matricule=:mat");
    $updLoc->bindParam(":solde", $nouveauSolde, PDO::PARAM_STR);
    $updLoc->bindParam(":mat", $matricule, PDO::PARAM_STR);
    $updLoc->execute();

    // 5. Mettre à jour loyer
    $nouvelleAvance = floatval($loyer['avance']) + $montantPaye;
    $nouveauReste = floatval($loyer['montant']) - $nouvelleAvance;
    if ($nouveauReste < 0) $nouveauReste = 0;
    $etatLoyer = $nouveauReste == 0 ? 'Payer' : 'partiel';

    $updLoyer = $pdo->prepare("UPDATE loyer SET avance=:av, reste=:reste, etat=:etat WHERE numero=:num");
    $updLoyer->bindParam(":av", $nouvelleAvance);
    $updLoyer->bindParam(":reste", $nouveauReste);
    $updLoyer->bindParam(":etat", $etatLoyer);
    $updLoyer->bindParam(":num", $id_loyer);
    $updLoyer->execute();

    // 6. Insérer paiement Succes
    $id_paiement = "PAYEMENT". date('YmdHis');
    $date_paiement = date('Y-m-d');
    $reqPay = $pdo->prepare("INSERT INTO paiement (id_paiement, montant, recu_de, nom_prenom, date_paiement, mode_reglement, numero_reglement, caisse, type, id_loyer, saisi_par, etat) VALUES (:id,:montant,:recu,:nom,:date_p,:mode,:num_reg,:caisse,:type,:id_loyer,:saisi,:etat)");
    $recu = "Solde compte";
    $mode = "Solde";
    $numReg = $id_loyer;
    $caisse = "Mobile";
    $type = "Loyer";
    $valider = "SOLDE";
    $etatPay = "Succes";
    $reqPay->bindParam(":id", $id_paiement);
    $reqPay->bindParam(":montant", $montantPaye);
    $reqPay->bindParam(":recu", $recu);
    $reqPay->bindParam(":nom", $matricule);
    $reqPay->bindParam(":date_p", $date_paiement);
    $reqPay->bindParam(":mode", $mode);
    $reqPay->bindParam(":num_reg", $numReg);
    $reqPay->bindParam(":caisse", $caisse);
    $reqPay->bindParam(":type", $type);
    $reqPay->bindParam(":id_loyer", $id_loyer);
    $reqPay->bindParam(":saisi", $matricule);
    $reqPay->bindParam(":etat", $etatPay);
    $reqPay->execute();

    $pdo->commit();

    // 7. NOTIF PAIEMENT RÉUSSI -> ENREGISTREE + PUSH
    sendPushAndSave($pdo, $matricule,
        'paiement_succes',
        "Loyer payé avec succès ✅",
        "Paiement de ".number_format($montantPaye,0,',',' ')." FCFA pour {$loyer['mois']} {$loyer['annee']} validé. Reste: ".number_format($nouveauReste,0,',',' ')." FCFA. Nouveau solde: ".number_format($nouveauSolde,0,',',' ')." FCFA.",
        [
            'id_paiement'=>$id_paiement,
            'id_loyer'=>$id_loyer,
            'mois'=>$loyer['mois'],
            'annee'=>$loyer['annee'],
            'nouveau_solde'=>$nouveauSolde,
            'reste'=>$nouveauReste
        ]
    );

    echo json_encode([
        "success"=>true,
        "message"=>"Paiement effectué avec succès",
        "id_paiement"=>$id_paiement,
        "nouveau_solde"=>$nouveauSolde,
        "nouveau_reste"=>$nouveauReste,
        "etat_loyer"=>$etatLoyer
    ], JSON_UNESCAPED_UNICODE);

} catch(Exception $e) {
    if($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(["success"=>false, "message"=>$e->getMessage()]);
}