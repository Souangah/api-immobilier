<?php

try {

    $pdo = new PDO('mysql:host=localhost;dbname=u339515146_DemoImmobilier','u339515146_demoimmobilier','Demo_Immobilier01@!');

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

} catch (PDOException $e) {

    die("Erreur connexion : " . $e->getMessage());
}