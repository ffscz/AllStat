<?php

/**
 * Ecomail (https://api2.ecomailapp.cz): ROZPRACOVANÉ, engine dopíše samostatná větev práce.
 * Ukládání a přepočet denních metrik jsou společné s Leadhubem (lib/email.php).
 */

require_once __DIR__ . '/email.php';

function allstat_engine_ecomail(PDO $pdo, array $config, array $connection, string $token, string $startDate, string $endDate, array $recipe): array
{
    throw new RuntimeException('Ecomail: synchronizace zatím není hotová.');
}

function allstat_ecomail_test(array $connection, string $key): array
{
    return ['ok' => false, 'message' => t('Ecomail: test napojení zatím není hotový.')];
}
