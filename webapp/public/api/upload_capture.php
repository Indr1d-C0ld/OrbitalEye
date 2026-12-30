<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

$studyId = (int) ($_POST['study_id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study) {
    respond_json(['error' => 'Studio non trovato'], 404);
}

if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    respond_json(['error' => 'Caricamento file non riuscito'], 400);
}

$allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($_FILES['image']['tmp_name']);

if (!isset($allowed[$mime])) {
    respond_json(['error' => 'Formato non supportato (usare PNG, JPEG o WEBP)'], 400);
}

// Stesso tetto del servizio di analisi (MAX_IMAGE_PIXELS in core/utils.py),
// letto dalla sola intestazione: meglio rifiutare subito con un messaggio
// chiaro che archiviare un'immagine che poi nessuna analisi può elaborare.
$probe = @getimagesize($_FILES['image']['tmp_name']);
if (!$probe || $probe[0] < 1 || $probe[1] < 1) {
    respond_json(['error' => 'Immagine non leggibile'], 400);
}
if ($probe[0] * $probe[1] > 25000000) {
    respond_json(['error' => "Immagine troppo grande ({$probe[0]}×{$probe[1]} px, massimo 25 megapixel): riducila prima di caricarla."], 400);
}

// Prima di archiviare il file: un ritaglio non valido non deve lasciarne uno orfano.
$sourceCaptureId = (int) ($_POST['source_capture_id'] ?? 0);
$sourceCapture = $sourceCaptureId ? Capture::find($sourceCaptureId) : null;
if ($sourceCaptureId && !$sourceCapture) {
    respond_json(['error' => 'La ripresa di origine non esiste più: senza, area e scala della copia non sarebbero note.'], 404);
}
try {
    $crop = $sourceCapture ? DerivedCapture::crop($_POST) : null;
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
}

$ext = $allowed[$mime];
$id = bin2hex(random_bytes(8));
$destDir = Config::storageRoot() . '/raw';
if (!is_dir($destDir)) {
    mkdir($destDir, 0770, true);
}
$destPath = $destDir . '/' . $id . '.' . $ext;

if (!move_uploaded_file($_FILES['image']['tmp_name'], $destPath)) {
    respond_json(['error' => 'Impossibile salvare il file'], 500);
}

$size = @getimagesize($destPath);
$width = $size[0] ?? null;
$height = $size[1] ?? null;

$label = trim($_POST['label'] ?? '') ?: null;
$captureDate = trim($_POST['capture_date'] ?? '') ?: null;

$meta = ['original_filename' => $_FILES['image']['name']];
// Fonte dichiarata dall'analista per un'immagine caricata a mano: è ciò che
// verrà citato nelle didascalie e sull'immagine quando la si condivide.
$attribution = trim(mb_substr((string) ($_POST['attribution'] ?? ''), 0, 200));
if ($attribution !== '') {
    $meta['attribution'] = $attribution;
}
if ($sourceCapture) {
    // "Salva come nuova ripresa" e "Salva ritaglio" della vista di analisi.
    [$derived, $captureDate] = DerivedCapture::describe($sourceCapture, $crop, $width, $height, $captureDate);
    $meta += $derived;
}

$captureId = CaptureStore::create(
    $studyId,
    $label,
    'upload',
    $captureDate,
    'raw/' . basename($destPath),
    $width,
    $height,
    $meta
);

Study::touch($studyId);

respond_json([
    'id' => $captureId,
    'relative_path' => 'raw/' . basename($destPath),
    'url' => storage_url('raw/' . basename($destPath)),
    'width' => $width,
    'height' => $height,
]);
