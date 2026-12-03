<?php
/**
 * PDF file serving endpoint
 * Streams PDF files without exposing their real path.
 */
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';

$config     = bootstrap();
$pdfManager = new PDF($config);

$pdfId    = (int)get('id', 0);
$token    = get('token', '');
$token    = is_string($token) ? $token : ''; // token[]=x used to throw a TypeError (500)
$download = get('download', '') === '1';

if (!$pdfId) {
    http_response_code(400);
    exit('Missing ID.');
}

$pdf = Database::fetchOne('SELECT * FROM pdf_documents WHERE id = ? AND status = ?', [$pdfId, 'active']);
if (!$pdf) {
    http_response_code(404);
    exit('Document not found.');
}

// Logged in = a session belonging to an account that is still active
// (isLoggedIn() alone trusted sessions of deactivated / deleted users).
$loggedIn = $auth->currentUser() !== null;

// ------------------------------------------------------------------
// Share-link token: validated the same way whatever the visibility.
// Previously only private documents checked it, so ANY token value
// (e.g. ?token=x) bypassed "enable_public_view = off" for public PDFs.
// ------------------------------------------------------------------
$validToken = false;
if ($token !== '') {
    // Read-only check — do NOT re-verify the password here (this endpoint
    // is hit repeatedly by range requests while the PDF loads) and do NOT
    // increment view_count here (that happens once, at the viewer page
    // level, in viewer/index.php). Password-protected links instead rely
    // on the session flag set once the visitor cleared the password gate.
    $link = $pdfManager->getShareLinkByToken($token);
    if (!$link || (int)$link['pdf_id'] !== $pdfId) {
        http_response_code(403);
        exit('Access denied.');
    }
    $check = $pdfManager->checkShareLink($link);
    $passwordOk = !$link['password'] || !empty($_SESSION['share_verified'][$token]);
    // The viewer page counts the view *before* PDF.js requests the file,
    // so the last permitted view would otherwise hit "limit_reached" here
    // and never load. Allow it when this session was granted that view.
    $allowedReasons = ['invalid_password'];
    if (!empty($_SESSION['share_granted'][$token])) {
        $allowedReasons[] = 'limit_reached';
    }
    if ((!$check['ok'] && !in_array($check['reason'], $allowedReasons, true)) || !$passwordOk) {
        http_response_code(403);
        exit('Access denied.');
    }
    $validToken = true;
}

// Access control
if ($pdf['visibility'] === 'private' && !$validToken && !$loggedIn) {
    http_response_code(403);
    exit('Authentication required.');
}

// Public viewing check
if (!getSetting('enable_public_view', true) && !$loggedIn && !$validToken) {
    http_response_code(403);
    exit('Login required.');
}

// Download check
if ($download && (!$pdf['enable_download'] || !getSetting('enable_download', true))) {
    http_response_code(403);
    exit('Download not allowed.');
}

// All access decisions are made: release the session lock now. Streaming can
// take a long time and PHP keeps the session file locked until the script
// ends, which serialised PDF.js's parallel range requests and froze every
// other tab of the same visitor (admin pages, the viewer) during a download.
session_write_close();

$filePath = $pdf['file_path'];
if (!is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    exit('File not found on server.');
}

clearstatcache(true, $filePath);
$fileSize = (int)filesize($filePath);
$filename = preg_replace('/[^a-zA-Z0-9_-]/', '-', $pdf['title']) . '.pdf';

// Range request support (for large PDFs / PDF.js)
$start = 0;
$end   = $fileSize - 1;

// Only a syntactically valid single "bytes=" range is honoured; anything else
// (unknown unit, garbage) is ignored and the full file is sent with 200, as
// RFC 9110 requires. Previously an unparsable Range header produced a 206.
$range = $_SERVER['HTTP_RANGE'] ?? '';
if (is_string($range) && preg_match('/^\s*bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*(?:,|$)/i', $range, $m)
    && ($m[1] !== '' || $m[2] !== '')
    && !($m[1] !== '' && $m[2] !== '' && (int)$m[2] < (int)$m[1])) { // "5-2" is invalid → ignore
    if ($m[1] === '') {
        // Suffix range "bytes=-N" means the LAST N bytes, not bytes 0..N.
        $start = max(0, $fileSize - (int)$m[2]);
        $end   = $fileSize - 1;
        if ((int)$m[2] === 0) {
            $start = $fileSize; // "bytes=-0" is unsatisfiable
        }
    } else {
        $start = (int)$m[1];
        $end   = $m[2] !== '' ? (int)$m[2] : $fileSize - 1;
    }
    // A range end past EOF must be clamped, otherwise Content-Length
    // advertises more bytes than are sent and the client hangs/errors.
    $end = min($end, $fileSize - 1);
    if ($start > $end || $start >= $fileSize) {
        http_response_code(416);
        header("Content-Range: bytes */{$fileSize}");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
} else {
    http_response_code(200);
}

$length = $end - $start + 1;

header('Content-Type: application/pdf');
header('Content-Length: ' . $length);
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');

if ($download) {
    header('Content-Disposition: attachment; filename="' . $filename . '"');
} else {
    header('Content-Disposition: inline; filename="' . $filename . '"');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' || $length <= 0) {
    exit;
}

// Stream the raw bytes: no output compression / buffering layered on top
// (Content-Length / Content-Range describe the uncompressed file).
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) { @ob_end_clean(); }
@set_time_limit(0); // a large download to a slow client must not be cut off

// Stream file
$fh = fopen($filePath, 'rb');
if ($fh === false) {
    exit;
}
fseek($fh, $start);
$remaining = $length;
while ($remaining > 0 && !feof($fh)) {
    $data = fread($fh, min(65536, $remaining));
    if ($data === false || $data === '') break;
    echo $data;
    flush();
    $remaining -= strlen($data);
    if (connection_aborted()) break;
}
fclose($fh);
