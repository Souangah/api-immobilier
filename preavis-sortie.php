<?php
// ============================================================
// preavis-sortie.php  (à placer dans sidneyespace.net/paiement/)
//
// La table `preavis` contient les préavis ET les échéances.
// On les distingue par le préfixe de l'id :
//   PREAVISCONTRAT0541334915  -> préfixe "PREAVIS" + numéro du contrat
//
// GET  ?matricule=XXX
//      -> préavis du locataire (préfixe PREAVIS) à l'état "En cours" ou "Actif"
// POST { matricule, id_preavis, date_preavis (YYYY-MM-DD), motif }
//      -> active un préavis "En cours" : date et motif enregistrés, état = "Actif"
//
// Table preavis : id_preavis, id_contrat, local, locataire,
//                 date_preavis, motif, etat
//
// À l'activation d'un préavis, le locataire reçoit une notification
// dans l'application (table notifications_app) + une notification push Expo.
//
// Toutes les requêtes sont préparées et liées avec bindParam.
// ============================================================
ob_start();
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    ob_end_clean();
    exit;
}

ini_set('display_errors', 0);
error_reporting(0);
date_default_timezone_set('Africa/Abidjan');

// Préfixe de l'id qui identifie un préavis (les échéances ont un autre préfixe)
const PREFIXE_PREAVIS = 'PREAVIS';

function reponse($data) {
    ob_end_clean();
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================
// Notification au locataire (application mobile)
//  1) enregistre la notification dans notifications_app
//  2) envoie la notification push Expo
// Ne lève jamais d'exception : un problème de notification
// ne doit pas annuler l'activation du préavis.
// ============================================================
function notifierLocataire(PDO $pdo, $matricule, $type, $titre, $message, $refId)
{
    // 1) Notification dans l'application
    try {
        $notifId     = 'notif' . time() . mt_rand(100, 999);
        $notifDate   = date('Y-m-d H:i:s');
        $notifStatut = 'non_lu';

        $stmtNotif = $pdo->prepare("
            INSERT INTO notifications_app (id, locataire, type, titre, message, date, statut)
            VALUES (:id, :loc, :type, :titre, :msg, :date, :statut)
        ");
        $stmtNotif->bindParam(':id', $notifId, PDO::PARAM_STR);
        $stmtNotif->bindParam(':loc', $matricule, PDO::PARAM_STR);
        $stmtNotif->bindParam(':type', $type, PDO::PARAM_STR);
        $stmtNotif->bindParam(':titre', $titre, PDO::PARAM_STR);
        $stmtNotif->bindParam(':msg', $message, PDO::PARAM_STR);
        $stmtNotif->bindParam(':date', $notifDate, PDO::PARAM_STR);
        $stmtNotif->bindParam(':statut', $notifStatut, PDO::PARAM_STR);
        $stmtNotif->execute();
    } catch (Exception $e) {
        // on continue : on tente quand même le push
    }

    // 2) Notification push (Expo)
    try {
        $reqToken = $pdo->prepare("SELECT tokens FROM push_token WHERE locataire = :locataire");
        $reqToken->bindParam(':locataire', $matricule, PDO::PARAM_STR);
        $reqToken->execute();
        $tokenRows = $reqToken->fetchAll();

        $messagesPush = [];
        foreach ($tokenRows as $tokenRow) {
            $token = trim($tokenRow['tokens'] ?? '');
            if ($token === '') continue;
            $messagesPush[] = [
                'to'       => $token,
                'sound'    => 'default',
                'priority' => 'high',
                'title'    => $titre,
                'body'     => $message,
                'data'     => ['type' => $type, 'id' => $refId]
            ];
        }

        if (!empty($messagesPush) && function_exists('curl_init')) {
            $ch = curl_init('https://exp.host/--/api/v2/push/send');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_POSTFIELDS     => json_encode($messagesPush),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5
            ]);
            curl_exec($ch);
            curl_close($ch);
        }
    } catch (Exception $e) {
        // le push est facultatif
    }
}

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $motifPrefixe = PREFIXE_PREAVIS . '%';

    // ================= GET : préavis En cours / Actif =================
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $matricule = trim($_GET['matricule'] ?? '');
        if ($matricule === '') {
            reponse(["success" => false, "message" => "matricule requis"]);
        }

        // 1. Le locataire existe ?
        $stmt = $pdo->prepare("SELECT matricule FROM locataire WHERE matricule = :mat LIMIT 1");
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->execute();
        if (!$stmt->fetch()) {
            reponse(["success" => false, "message" => "Locataire introuvable"]);
        }

        // 2. Préavis du locataire : préfixe PREAVIS, état En cours ou Actif
        $stmt = $pdo->prepare("
            SELECT
                p.id_preavis,
                p.id_contrat,
                p.local AS local_code,
                p.date_preavis,
                p.motif,
                p.etat,
                lc.intitule AS intitule_local
            FROM preavis p
            LEFT JOIN local lc ON lc.code = p.local
            WHERE p.locataire = :mat
              AND p.id_preavis LIKE :prefixe
              AND LOWER(TRIM(p.etat)) IN ('en cours', 'actif')
            ORDER BY p.date_preavis ASC, p.id_preavis ASC
        ");
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->bindParam(':prefixe', $motifPrefixe, PDO::PARAM_STR);
        $stmt->execute();
        $preavis = $stmt->fetchAll();

        reponse([
            "success" => true,
            "preavis" => $preavis
        ]);
    }

    // ================= POST : activer un préavis =================
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input      = json_decode(file_get_contents("php://input"), true) ?? [];
        $matricule  = trim($input['matricule'] ?? '');
        $idPreavis  = trim($input['id_preavis'] ?? '');
        $datePreavis = trim($input['date_preavis'] ?? '');
        $motif      = trim($input['motif'] ?? '');

        if ($matricule === '' || $idPreavis === '') {
            reponse(["success" => false, "message" => "matricule et préavis requis"]);
        }
        if (mb_strlen($motif, 'UTF-8') < 10) {
            reponse(["success" => false, "message" => "Le motif doit contenir au moins 10 caractères"]);
        }
        if (strpos($idPreavis, PREFIXE_PREAVIS) !== 0) {
            reponse(["success" => false, "message" => "Ce n'est pas un préavis"]);
        }

        // Date choisie par le locataire : format valide et pas dans le passé
        $d = DateTime::createFromFormat('Y-m-d', $datePreavis);
        if (!$d || $d->format('Y-m-d') !== $datePreavis) {
            reponse(["success" => false, "message" => "Date invalide"]);
        }
        if ($datePreavis < date('Y-m-d')) {
            reponse(["success" => false, "message" => "La date ne peut pas être dans le passé"]);
        }

        // 1. Le préavis appartient au locataire ?
        $stmt = $pdo->prepare("
            SELECT id_preavis, id_contrat, etat
            FROM preavis
            WHERE id_preavis = :id
              AND locataire = :mat
            LIMIT 1
        ");
        $stmt->bindParam(':id', $idPreavis, PDO::PARAM_STR);
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->execute();
        $preavis = $stmt->fetch();
        if (!$preavis) {
            reponse(["success" => false, "message" => "Préavis introuvable"]);
        }

        // 2. Il doit être "En cours"
        $etatActuel = mb_strtolower(trim($preavis['etat']), 'UTF-8');
        if ($etatActuel === 'actif') {
            reponse(["success" => false, "message" => "Ce préavis est déjà actif"]);
        }
        if ($etatActuel !== 'en cours') {
            reponse(["success" => false, "message" => "Ce préavis ne peut pas être activé (état : " . $preavis['etat'] . ")"]);
        }

        // 3. Activation : date et motif enregistrés, état = Actif
        $nouvelEtat = 'Actif';
        $stmt = $pdo->prepare("
            UPDATE preavis
            SET etat = :nouvel_etat,
                date_preavis = :date_preavis,
                motif = :motif
            WHERE id_preavis = :id
              AND locataire = :mat
              AND LOWER(TRIM(etat)) = 'en cours'
        ");
        $stmt->bindParam(':nouvel_etat', $nouvelEtat, PDO::PARAM_STR);
        $stmt->bindParam(':date_preavis', $datePreavis, PDO::PARAM_STR);
        $stmt->bindParam(':motif', $motif, PDO::PARAM_STR);
        $stmt->bindParam(':id', $idPreavis, PDO::PARAM_STR);
        $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $stmt->execute();

        if ($stmt->rowCount() < 1) {
            reponse(["success" => false, "message" => "Le préavis n'a pas pu être activé (déjà traité ?)"]);
        }

        // 4. Notification au locataire (application + push)
        $dateAffichee = $d->format('d/m/Y');
        $titreNotif   = 'Préavis activé ✅';
        $messageNotif = "Votre préavis du $dateAffichee (contrat " . $preavis['id_contrat'] . ") a bien été activé.";
        $typeNotif    = 'preavis_actif';
        notifierLocataire($pdo, $matricule, $typeNotif, $titreNotif, $messageNotif, $idPreavis);

        reponse([
            "success"    => true,
            "message"    => "Préavis activé, état : Actif",
            "id_preavis" => $idPreavis
        ]);
    }

    reponse(["success" => false, "message" => "Méthode non autorisée"]);

} catch (Exception $e) {
    reponse(["success" => false, "message" => "Erreur serveur", "error" => $e->getMessage()]);
}