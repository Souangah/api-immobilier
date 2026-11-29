<?php
ob_start();
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { ob_end_clean(); exit(0); }
ini_set('display_errors',0); error_reporting(0);

// --- LES 5 TYPES AUTORISÉS, SANS SOUS-CATÉGORIE ---
$TITRES_AUTORISES = [
    "Défaillance structurelle du bien: fuite, électricité, porte, serrure, peinture",
    "Matériel du mandant défectueux: chauffe-eau, climatiseur, placards, termites",
    "Non-jouissance: pas d'eau SODECI, pas de courant CIE, pas de compteur",
    "Litige Financier: Créance branchement CIE/SODECI, Mode de paiement",
    "Autres imprévus : (à renseigner)",
];

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
} catch(Exception $e){ ob_end_clean(); echo json_encode(["success"=>false,"message"=>"DB error"]); exit; }

// ---------- GET ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $matricule = $_GET['matricule']?? '';
    if (!$matricule) { ob_end_clean(); echo json_encode(["success"=>false,"message"=>"matricule manquant"]); exit; }
    $sql = "SELECT * FROM nouvelle_reclamation WHERE locataire = :mat ORDER BY date_reclamation DESC, heure_reclamation DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
    $stmt->execute();
    ob_end_clean();
    echo json_encode(["success"=>true, "reclamations"=>$stmt->fetchAll()]);
    exit;
}

// ---------- POST ----------
try {
    $input = json_decode(file_get_contents("php://input"), true);
    $matricule = trim($input['matricule']?? $_POST['matricule']?? '');
    $titre = trim($input['titre']?? '');
    $objet = trim($input['objet']?? '');
    $contratDemande = trim($input['contrat']?? $_POST['contrat']?? '');
    $localDemande = trim($input['local']?? $_POST['local']?? '');
    $mandatDemande = trim($input['mandat']?? $_POST['mandat']?? '');

    if (!$matricule ||!$titre ||!$objet) throw new Exception("Champs obligatoires manquants");
    if (mb_strlen($objet) < 10) throw new Exception("Objet trop court (10 car min)");

    // Vérifie que le titre est bien l'un des 5 types
    if (!in_array($titre, $TITRES_AUTORISES)) {
        throw new Exception("Type de réclamation invalide");
    }

    // --- 1. Récupérer TOUS les contrats Actifs, pas LIMIT 1 ---
    $stmt = $pdo->prepare("
        SELECT c.numero AS contrat_num, c.local AS local_code, l.mandat AS mandat_num, l.code
        FROM contrat c
        JOIN local l ON l.code = c.local
        WHERE c.locataire = :mat AND c.etat = 'Actif'
    ");
    $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
    $stmt->execute();
    $contratsActifs = $stmt->fetchAll();

    if (empty($contratsActifs)) {
        $stmt = $pdo->prepare("SELECT numero AS contrat_num, local AS local_code FROM contrat WHERE locataire = :mat ORDER BY date_entree DESC LIMIT 1");
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->execute();
        $fallback = $stmt->fetch();
        if ($fallback) {
            $stmt2 = $pdo->prepare("SELECT mandat AS mandat_num FROM local WHERE code = :code LIMIT 1");
            $stmt2->bindParam(':code', $fallback['local_code'], PDO::PARAM_STR);
            $stmt2->execute();
            $info2 = $stmt2->fetch();
            $fallback['mandat_num'] = $info2['mandat_num']?? '';
            $contratsActifs = [$fallback];
        }
    }

    if (empty($contratsActifs)) {
        throw new Exception("Contrat ou local introuvable pour ce locataire");
    }

    // --- 2. Choisir le bon contrat ---
    $info = null;

    if ($contratDemande !== '') {
        foreach ($contratsActifs as $c) {
            if (String($c['contrat_num']) === String($contratDemande) || String($c['local_code']) === String($localDemande)) {
                $info = $c;
                break;
            }
        }
        if (!$info) {
            throw new Exception("Ce contrat ne vous appartient pas ou n'est plus Actif");
        }
    } elseif (count($contratsActifs) === 1) {
        $info = $contratsActifs[0];
    } else {
        throw new Exception("Choisissez le logement concerné par la réclamation");
    }

    $contrat_num = $info['contrat_num'];
    $local_code = $info['local_code'];
    $mandat_num = $info['mandat_num']?? $mandatDemande;

    $attempt = 0;
    do {
        $reclamation_id = str_pad(mt_rand(1000, 9999), 4, '0', STR_PAD_LEFT);
        $check = $pdo->prepare("SELECT reclamation_id FROM nouvelle_reclamation WHERE reclamation_id = :id LIMIT 1");
        $check->bindParam(':id', $reclamation_id, PDO::PARAM_STR);
        $check->execute();
        $exists = $check->fetch();
        $attempt++;
        if ($attempt > 20) {
            $max = $pdo->query("SELECT MAX(CAST(reclamation_id AS UNSIGNED)) as maxid FROM nouvelle_reclamation WHERE reclamation_id REGEXP '^[0-9]{4}$'")->fetch();
            $next = intval($max['maxid']?? 1000) + 1;
            if ($next > 9999) $next = 1000;
            $reclamation_id = str_pad($next, 4, '0', STR_PAD_LEFT);
            break;
        }
    } while ($exists);

    $maxOrdre = $pdo->query("SELECT MAX(CAST(ordre AS UNSIGNED)) as maxordre FROM nouvelle_reclamation")->fetch();
    $nextOrdre = intval($maxOrdre['maxordre']?? 0) + 1;
    $ordre = str_pad($nextOrdre, 3, '0', STR_PAD_LEFT);

    $date = date('Y-m-d');
    $heure = date('H:i:s');
    $etat = 'En attente';
    $cible = 'locataire';
    $mandant = $mandat_num;

    $sql = "INSERT INTO nouvelle_reclamation
            (reclamation_id, ordre, cilble, mandant, mandat, locataire, contrat, local, titre, objet, date_reclamation, heure_reclamation, saisir_par, etat)
            VALUES
            (:id, :ordre, :cible, :mandant, :mandat, :locataire, :contrat, :local, :titre, :objet, :date_rec, :heure_rec, :saisir, :etat)";

    $stmt = $pdo->prepare($sql);
    $stmt->bindParam(':id', $reclamation_id, PDO::PARAM_STR);
    $stmt->bindParam(':ordre', $ordre, PDO::PARAM_STR);
    $stmt->bindParam(':cible', $cible, PDO::PARAM_STR);
    $stmt->bindParam(':mandant', $mandant, PDO::PARAM_STR);
    $stmt->bindParam(':mandat', $mandat_num, PDO::PARAM_STR);
    $stmt->bindParam(':locataire', $matricule, PDO::PARAM_STR);
    $stmt->bindParam(':contrat', $contrat_num, PDO::PARAM_STR);
    $stmt->bindParam(':local', $local_code, PDO::PARAM_STR);
    $stmt->bindParam(':titre', $titre, PDO::PARAM_STR);
    $stmt->bindParam(':objet', $objet, PDO::PARAM_STR);
    $stmt->bindParam(':date_rec', $date, PDO::PARAM_STR);
    $stmt->bindParam(':heure_rec', $heure, PDO::PARAM_STR);
    $stmt->bindParam(':saisir', $matricule, PDO::PARAM_STR);
    $stmt->bindParam(':etat', $etat, PDO::PARAM_STR);
    $stmt->execute();

    // ========== NOTIFICATION ==========
    $notif_id = 'notif' . time() . '' . $reclamation_id;
    $notif_type = 'reclamation';
    $notif_titre = 'Réclamation envoyée';
    $notif_message = "Votre réclamation #$reclamation_id : $titre a bien été enregistrée. Nous traitons votre demande.";
    $notif_date = date('Y-m-d H:i:s');
    $notif_statut = 'non_lu';

    $stmtNotif = $pdo->prepare("INSERT INTO notifications_app (id, locataire, type, titre, message, date, statut) VALUES (:id, :loc, :type, :titre, :msg, :date, :statut)");
    $stmtNotif->execute([
        ':id' => $notif_id,
        ':loc' => $matricule,
        ':type' => $notif_type,
        ':titre' => $notif_titre,
        ':msg' => $notif_message,
        ':date' => $notif_date,
        ':statut' => $notif_statut
    ]);

    // Push notification
    $reqToken = $pdo->prepare("SELECT tokens FROM push_token WHERE locataire=:locataire LIMIT 1");
    $reqToken->bindParam(":locataire", $matricule, PDO::PARAM_STR);
    $reqToken->execute();
    $tokenRow = $reqToken->fetch();
    if ($tokenRow && !empty($tokenRow['tokens'])) {
        $push = [
            'to' => trim($tokenRow['tokens']),
            'sound' => 'default',
            'priority' => 'high',
            'title' => "Réclamation #$reclamation_id envoyée 📩",
            'body' => "$titre - En attente de traitement",
            'data' => ['type'=>'reclamation', 'id'=>$reclamation_id]
        ];
        $ch = curl_init('https://exp.host/--/api/v2/push/send');
        curl_setopt_array($ch, [
            CURLOPT_POST=>true,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($push),
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_TIMEOUT=>5
        ]);
        curl_exec($ch); curl_close($ch);
    }

    ob_end_clean();
    echo json_encode([
        "success"=>true,
        "message"=>"Réclamation enregistrée",
        "reclamation_id"=>$reclamation_id,
        "ordre"=>$ordre,
        "mandat"=>$mandat_num,
        "contrat"=>$contrat_num,
        "local"=>$local_code,
        "titre"=>$titre
    ]);

} catch(Exception $e){
    ob_end_clean();
    echo json_encode(["success"=>false, "message"=>$e->getMessage()]);
}