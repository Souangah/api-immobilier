<?php
// ============================================================
//  API de succès de rechargement - SIDNEY ESPACE
//  Reçoit ?numero=RCH..., crédite le compte UNE seule fois,
//  envoie la notification push puis rouvre l'application.
// ============================================================

$numero = trim($_GET['numero'] ?? '');
if ($numero === '' || !preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $numero)) {
    http_response_code(400);
    die("Numéro manquant ou invalide");
}

// Connexion BDD
$pdo = new PDO('mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4','u339515146_demoimmobilier','Demo_Immobilier01@!', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);

/**
 * Enregistre la notification en base puis envoie le push Expo.
 */
function sendPush(PDO $pdo, string $locataire, string $type, string $titre, string $message, string $ref): void
{
    $id = 'notif_' . date("YmdHis") . '_' . mt_rand(1000, 9999);
    $pdo->prepare(
        "INSERT INTO notifications_app (id, locataire, type, titre, message, date, statut)
         VALUES (:id, :loc, :type, :titre, :msg, NOW(), 'non_lu')"
    )->execute([
        ':id' => $id, ':loc' => $locataire, ':type' => $type,
        ':titre' => $titre, ':msg' => $message,
    ]);

    $stmt = $pdo->prepare("SELECT tokens FROM push_token WHERE locataire = :loc LIMIT 1");
    $stmt->execute([':loc' => $locataire]);
    $row = $stmt->fetch();
    if (!$row || empty($row['tokens'])) return;

    $raw     = trim($row['tokens']);
    $decoded = json_decode($raw, true);
    $tokens  = is_array($decoded) ? array_filter($decoded) : [trim($raw, '"[] ')];

    $messages = [];
    foreach ($tokens as $tok) {
        $tok = trim((string)$tok, '" ');
        if (strpos($tok, 'ExponentPushToken') !== 0) continue;
        $messages[] = [
            'to'        => $tok,
            'sound'     => 'default',
            'priority'  => 'high',
            'channelId' => 'default',
            'title'     => $titre,
            'body'      => $message,
            'data'      => ['type' => $type, 'id' => $ref, 'numero' => $ref],
        ];
    }
    if (empty($messages)) return;

    $ch = curl_init('https://exp.host/--/api/v2/push/send');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($messages),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// ------------------------------------------------------------
//  Traitement du rechargement
//  $statut : 'ok' (crédité ou déjà payé) | 'introuvable' | 'erreur'
// ------------------------------------------------------------
$statut = 'erreur';

try {
    $stmt = $pdo->prepare(
        "SELECT rechargement_id, locataire, montant, etat
         FROM rechagement WHERE rechargement_id = :id LIMIT 1"
    );
    $stmt->execute([':id' => $numero]);
    $row = $stmt->fetch();

    if (!$row) {
        $statut = 'introuvable';
    } else {
        $statut = 'ok';

        if ($row['etat'] !== 'paye') {

            // TODO SÉCURITÉ : vérifier ici auprès de Wave (API ou webhook) que le
            // paiement est réellement confirmé AVANT de passer l'état à 'paye'.

            // Passage à 'paye' de façon ATOMIQUE : un seul appel peut réussir,
            // même si le lien est ouvert deux fois (évite le double crédit).
            $upd = $pdo->prepare(
                "UPDATE rechagement SET etat = 'paye'
                 WHERE rechargement_id = :id AND etat <> 'paye'"
            );
            $upd->execute([':id' => $numero]);

            if ($upd->rowCount() === 1) {
                try {
                    $montant = (float)$row['montant'];

                    $credit = $pdo->prepare(
                        "UPDATE locataire
                         SET solde_compte = COALESCE(solde_compte, 0) + :m
                         WHERE matricule = :loc"
                    );
                    $credit->execute([':m' => $montant, ':loc' => $row['locataire']]);

                    $s = $pdo->prepare("SELECT solde_compte FROM locataire WHERE matricule = :loc LIMIT 1");
                    $s->execute([':loc' => $row['locataire']]);
                    $nouveau = (float)($s->fetch()['solde_compte'] ?? 0);

                    $msg = "Rechargement de " . number_format($montant, 0, ',', ' ')
                         . " FCFA réussi. Nouveau solde: " . number_format($nouveau, 0, ',', ' ') . " FCFA";

                    try {
                        sendPush($pdo, $row['locataire'], 'rechargement_succes', 'Rechargement réussi ✅', $msg, $numero);
                    } catch (Throwable $e) {
                        // Le push ne doit jamais bloquer le succès du rechargement
                        error_log("Push rechargement $numero : " . $e->getMessage());
                    }
                } catch (Throwable $e) {
                    // Crédit échoué : on remet l'état pour pouvoir réessayer
                    $pdo->prepare("UPDATE rechagement SET etat = :e WHERE rechargement_id = :id")
                        ->execute([':e' => $row['etat'], ':id' => $numero]);
                    throw $e;
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log("Rechargement $numero : " . $e->getMessage());
    $statut = 'erreur';
}

$deepLink   = "sidneyespace://paiement/success?numero=" . urlencode($numero);
$intentLink = "intent://paiement/success?numero=" . urlencode($numero) . "#Intent;scheme=sidneyespace;end";
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $statut === 'ok' ? 'Ouverture...' : 'Rechargement' ?></title>
<?php if ($statut === 'ok'): ?>
<script>
(function () {
    var isAndroid = /android/i.test(navigator.userAgent);
    var target = isAndroid ? <?= json_encode($intentLink) ?> : <?= json_encode($deepLink) ?>;
    var done = false;
    function openApp() {
        if (done) return;        // un seul déclenchement (pas de double ouverture)
        done = true;
        window.location.href = target;
    }
    window.addEventListener('load', openApp);
})();
</script>
<?php endif; ?>
</head>
<body style="font-family:system-ui;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#F0FDF4">
  <div style="background:white;padding:24px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,0.1);max-width:360px;width:90%">
<?php if ($statut === 'ok'): ?>
    <div style="font-size:40px">✅</div>
    <h3>Rechargement réussi</h3>
    <p style="color:#64748B">Ref: <?= htmlspecialchars($numero) ?></p>
    <p style="color:#64748B;font-size:13px">Si l'app ne s'ouvre pas, clique ci-dessous</p>
    <a href="<?= htmlspecialchars($intentLink) ?>" style="display:block;margin-top:16px;background:#0D5C2E;color:white;padding:14px;border-radius:12px;text-decoration:none;font-weight:800">Ouvrir SIDNEY ESPACE</a>
<?php elseif ($statut === 'introuvable'): ?>
    <div style="font-size:40px">⚠️</div>
    <h3>Référence introuvable</h3>
    <p style="color:#64748B">Ref: <?= htmlspecialchars($numero) ?></p>
    <p style="color:#64748B;font-size:13px">Ce rechargement n'existe pas. Retourne dans l'application.</p>
<?php else: ?>
    <div style="font-size:40px">❌</div>
    <h3>Une erreur est survenue</h3>
    <p style="color:#64748B">Ref: <?= htmlspecialchars($numero) ?></p>
    <p style="color:#64748B;font-size:13px">Ton paiement n'a pas pu être validé pour le moment. Réessaie dans quelques instants ou contacte le support.</p>
<?php endif; ?>
  </div>
</body>
</html>