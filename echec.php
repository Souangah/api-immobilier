<?php
$numero = trim($_GET['numero'] ?? $_GET['rechargement_id'] ?? '');
if (!$numero) die("Numéro manquant");

$pdo = new PDO(
    'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
    'u339515146_demoimmobilier',
    'Demo_Immobilier01@!',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

function sendPush($pdo, $locataire, $type, $titre, $message, $ref){
    $id = 'notif_'.date("YmdHis").'_'.mt_rand(1000,9999);
    $pdo->prepare("INSERT INTO notifications_app (id, locataire, type, titre, message, date, statut) VALUES (:id,:loc,:type,:titre,:msg,NOW(),'non_lu')")
        ->execute([':id'=>$id, ':loc'=>$locataire, ':type'=>$type, ':titre'=>$titre, ':msg'=>$message]);
    
    $stmt = $pdo->prepare("SELECT tokens FROM push_token WHERE locataire=:loc LIMIT 1");
    $stmt->execute([':loc'=>$locataire]);
    $row = $stmt->fetch();
    if(!$row || empty($row['tokens'])) return;

    $to = trim($row['tokens']);
    $decoded = json_decode($to, true);
    $tokens = is_array($decoded)? array_filter($decoded) : [trim($to,'"[] ')];

    $messages = [];
    foreach($tokens as $tok){
        $tok = trim($tok,'" ');
        if(!str_starts_with($tok, 'ExponentPushToken')) continue;
        $messages[] = [
            'to'=>$tok,
            'sound'=>'default',
            'priority'=>'high',
            'channelId'=>'default',
            'title'=>$titre,
            'body'=>$message,
            'data'=>['type'=>$type,'id'=>$ref,'numero'=>$ref]
        ];
    }
    if(empty($messages)) return;

    $ch = curl_init('https://exp.host/--/api/v2/push/send');
    curl_setopt_array($ch, [
        CURLOPT_POST=>true, 
        CURLOPT_HTTPHEADER=>['Content-Type: application/json'], 
        CURLOPT_POSTFIELDS=>json_encode($messages), 
        CURLOPT_RETURNTRANSFER=>true, 
        CURLOPT_TIMEOUT=>10
    ]);
    curl_exec($ch); 
    curl_close($ch);
}

try{
    $stmt = $pdo->prepare("SELECT rechargement_id, locataire, montant, etat FROM rechagement WHERE rechargement_id=:id LIMIT 1");
    $stmt->execute([':id'=>$numero]);
    $row = $stmt->fetch();
    
    // UNIQUEMENT SI PAS DEJA PAYE ET PAS DEJA ECHEC
    if($row && $row['etat'] !== 'echec' && $row['etat'] !== 'paye'){
        $pdo->prepare("UPDATE rechagement SET etat='echec' WHERE rechargement_id=:id")->execute([':id'=>$numero]);
        $msg = "Votre rechargement de ".number_format($row['montant'],0,',',' ')." FCFA a échoué. Aucun montant n'a été débité. Ref: $numero";
        sendPush($pdo, $row['locataire'], 'rechargement_echec', 'Rechargement échoué ❌', $msg, $numero);
    }
}catch(Exception $e){}

// LIENS SANS PACKAGE = ne redirige plus vers sidneyespace.net
$deepLink = "sidneyespace://paiement/echec?numero=".urlencode($numero);
$intentLink = "intent://paiement/echec?numero=".urlencode($numero)."#Intent;scheme=sidneyespace;end";
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Échec - Ouverture...</title>
<script>
function openApp(){
    window.location.href = "<?= $intentLink?>";
    setTimeout(function(){ window.location.href = "<?= $deepLink?>"; }, 300);
}
window.onload = openApp;
</script>
</head>
<body style="font-family:system-ui;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#FEF2F2">
  <div style="background:white;padding:24px;border-radius:16px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,0.1);max-width:360px;width:90%">
    <div style="font-size:40px">❌</div>
    <h3 style="color:#991B1B;margin:10px 0 0 0">Rechargement échoué</h3>
    <p style="color:#64748B;font-size:13px;margin-top:8px">Aucun montant n'a été débité.</p>
    <p style="font-size:11px;color:#94A3B8;margin-top:4px">Ref: <?= htmlspecialchars($numero)?></p>
    <a href="<?= htmlspecialchars($intentLink)?>" style="display:block;margin-top:20px;background:#0F172A;color:white;padding:14px;border-radius:12px;text-decoration:none;font-weight:800">Ouvrir SIDNEY ESPACE</a>
    <a href="<?= htmlspecialchars($deepLink)?>" style="display:block;margin-top:10px;color:#64748B;font-size:12px;text-decoration:none">Clique ici si rien ne se passe</a>
  </div>
</body>
</html>