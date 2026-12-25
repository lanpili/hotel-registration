<?php
require __DIR__ . '/app.php';
require_admin();
$hotelId=(int)($_SESSION['admin_hotel_id']??current_hotel()['id']);
$file=rows('SELECT f.*,g.booking_id FROM files f JOIN guests g ON g.id=f.guest_id JOIN bookings b ON b.id=g.booking_id WHERE f.id=:id AND b.hotel_id=:hotel',['id'=>(int)($_GET['id']??0),'hotel'=>$hotelId])[0]??null;
$path=$file?guest_file_path($file['stored_name'],(int)$file['booking_id']):'';
if(!$file||!preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)$/',$file['stored_name'])||!is_file($path)){http_response_code(404);exit;}
header('Content-Type: '.$file['mime']);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Disposition: inline; filename=\"".$file['stored_name']."\"; filename*=UTF-8''".rawurlencode($file['original_name']));
session_write_close();
readfile($path);
