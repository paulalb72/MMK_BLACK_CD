<?php
// Leitfaden-Anforderung (30.12.2026): E-Mail eintragen -> Link per Mail, Meldung an uns, Weiterleitung direkt zum PDF.
// Ein Mailfehler blockiert nie: Der Besucher landet immer beim PDF.
require_once __DIR__ . '/mail.php';

const LEITFADEN = '/downloads/leitfaden-sichere-softwareentwicklung-mit-ki.pdf';
const LEITFADEN_URL = 'https://makemyki.de' . LEITFADEN;

function weiter(string $ziel): never {
    header('Cache-Control: no-store');
    header('Location: ' . $ziel, true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') weiter('/#leitfaden');
$roh = $_POST['website_url'] ?? '';
if (!is_string($roh) || trim($roh) !== '') weiter('/');   // Honeypot
$email = $_POST['email'] ?? '';
$email = is_string($email) ? trim($email) : '';
if (strlen($email) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL)) weiter('/#leitfaden');
$kontakt = ($_POST['kontakt'] ?? '') === 'ja';

$ordner = __DIR__ . '/daten';
if (!is_dir($ordner)) @mkdir($ordner, 0750, true);

// Schutz vor Missbrauch: je Besucher 5 pro Stunde, je Adresse 2 pro Tag, insgesamt 200 pro Tag. Nur Hashwerte, nach einem Tag weg.
function versand_erlaubt(string $datei, string $email): bool {
    $teile = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
    $ip = end($teile) ?: ($_SERVER['REMOTE_ADDR'] ?? '?');
    $salz = env('BERICHT_SCHLUESSEL', 'leitfaden');
    $a = substr(hash('sha256', $salz . '|ip|' . $ip), 0, 20);
    $b = substr(hash('sha256', $salz . '|mail|' . strtolower($email)), 0, 20);
    $fh = @fopen($datei, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) return false;
    $jetzt = time();
    $liste = json_decode((string)stream_get_contents($fh), true);
    $liste = array_values(array_filter(is_array($liste) ? $liste : [], fn($e) => is_array($e) && ($e[0] ?? 0) > $jetzt - 86400));
    $vonIp = count(array_filter($liste, fn($e) => $e[1] === $a && $e[0] > $jetzt - 3600));
    $anMail = count(array_filter($liste, fn($e) => $e[2] === $b));
    $ok = $vonIp < 5 && $anMail < 2 && count($liste) < 200;
    if ($ok) $liste[] = [$jetzt, $a, $b];
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($liste));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $ok;
}

if (versand_erlaubt($ordner . '/leitfaden-limit.json', $email)) {
    $text = "Hallo,\n\nhier ist dein Leitfaden „Sichere Softwareentwicklung mit KI“:\n" . LEITFADEN_URL . "\n\n"
        . "Auf vier Seiten siehst du, wie Entwicklung, Test und Freigabe sauber getrennt werden und welche Daten eine KI überhaupt verarbeiten darf.\n\n"
        . "Du hast Fragen dazu? Antworte einfach auf diese Mail oder buche ein kostenloses Erstgespräch:\nhttps://calendly.com/makemyki-info\n\n"
        . "Viele Grüße\nThorben Kußler und Paul Alberts\nMakeMyKI\nhttps://makemyki.de\n\n"
        . "Impressum: https://makemyki.de/impressum/\nDu bekommst diese Mail, weil deine Adresse auf makemyki.de für den Leitfaden eingetragen wurde.\n";
    [$ok, $grund] = smtp_mail($email, 'Dein Leitfaden: Sichere Softwareentwicklung mit KI', $text);
    if (!$ok) error_log('MakeMyKI Leitfaden nicht zugestellt: ' . $grund);

    $seite = (string)parse_url($_SERVER['HTTP_REFERER'] ?? '/', PHP_URL_PATH) ?: '/';
    $betreff = 'Leitfaden angefordert von ' . $email;
    $info = "Leitfaden: Sichere Softwareentwicklung mit KI\nE-Mail: $email\n"
        . 'Kontakt per E-Mail erlaubt: ' . ($kontakt ? 'ja' : 'nein, nur Leitfaden') . "\nSeite: $seite\n"
        . 'Mail mit Link: ' . ($ok ? 'verschickt' : 'nicht zugestellt') . "\n\n---\nGesendet am " . date('d.m.Y H:i') . "\n";
    [$ok2, $grund2] = smtp_mail(env('MAIL_TO', env('SMTP_USER')), $betreff, $info, false, $email);
    if (!$ok2) {
        error_log('MakeMyKI Leitfaden-Meldung nicht zugestellt: ' . $grund2);
        @file_put_contents($ordner . '/nicht-zugestellt.txt', '=== ' . date('c') . " · $grund2\n$betreff\n$info\n", FILE_APPEND | LOCK_EX);
    }
    if (is_file(__DIR__ . '/../statistik/lib.php')) {
        try {
            require_once __DIR__ . '/../statistik/lib.php';
            statistik_ereignis('leitfaden_angefordert', $seite);
        } catch (Throwable $e) { /* Statistik darf nie blockieren */ }
    }
}
weiter(LEITFADEN);
