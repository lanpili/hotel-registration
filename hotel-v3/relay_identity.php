<?php
declare(strict_types=1);
// Avoid a network request during submission. Never infer a property from a hotel.
function relay_stay_identity(string $stay): ?array {
    if (!defined('PRIVATE_DIR') || !is_file(PRIVATE_DIR.'/hostex.sqlite')) return null;
    try {
        require_once __DIR__.'/hostex_sync.php';
        $config=hx_config();
        if (empty($config['enabled'])) return null;
        $stmt=hx_queue()->prepare('SELECT m.hotel,m.reservation,p.property FROM managed m
            JOIN relay_properties p ON m.stay=p.stay AND m.reservation=p.reservation WHERE m.stay=:stay');
        $stmt->bindValue(':stay',$stay,SQLITE3_TEXT);
        $row=$stmt->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$row || !hx_code($row['reservation']) || !is_int($row['property']) || $row['property']<=0
            || ($config['mapping'][$row['property']]??null)!==$row['hotel']) return null;
        return ['reservation_code'=>$row['reservation'],'property_id'=>$row['property']];
    } catch (Throwable) { return null; }
}
