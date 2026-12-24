<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Rapporti di analisi (vedi IntelReport).
 *  GET ?id=N                        anteprima della bozza, in una pagina a sé
 *  GET ?issue=N[&download=1]        un'edizione emessa, così com'era
 *  POST {action: create, study_id}  nuova bozza
 *  POST {action: save, id, …}       salva
 *  POST {action: issue, id}         emette un'edizione
 *  DELETE {id}                      rapporto e sue edizioni
 */
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    set_time_limit(120);
    $name = 'rapporto';
    if (!empty($_GET['issue'])) {
        $issue = IntelReport::findIssue((int) $_GET['issue']);
        $file = $issue ? realpath(Config::storageRoot() . '/' . $issue['paths']['html']) : false;
        if (!$file) {
            http_response_code(404);
            exit('Edizione non trovata');
        }
        // Un file cambiato dopo l'emissione non è più quello annotato nel registro.
        if (IntelReport::verifyIssue($issue) !== 'ok') {
            http_response_code(409);
            exit('Il file di questa edizione non corrisponde più all\'impronta registrata all\'emissione.');
        }
        $name = ExportBuilder::slug($issue['title'], 'rapporto') . '_ed' . $issue['number'];
    } else {
        $report = IntelReport::find((int) ($_GET['id'] ?? 0));
        if (!$report) {
            http_response_code(404);
            exit('Rapporto non trovato');
        }
    }
    // Una pagina ferma: niente script, niente rete, solo ciò che contiene.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'none'");
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    if (!empty($_GET['download'])) {
        header('Content-Disposition: attachment; filename="' . $name . '.html"');
    }
    if (isset($file)) {
        readfile($file);
    } else {
        ReportDocument::write(fopen('php://output', 'w'), $report);
    }
    exit;
}

$body = json_body();
try {
    if ($method === 'POST' && ($body['action'] ?? '') === 'create') {
        $study = Study::find((int) ($body['study_id'] ?? 0));
        if (!$study) {
            respond_json(['error' => 'Studio non trovato'], 404);
        }
        respond_json(['id' => IntelReport::create($study)]);
    }
    $id = (int) ($body['id'] ?? 0);
    if (!IntelReport::find($id)) {
        respond_json(['error' => 'Rapporto non trovato'], 404);
    }
    if ($method === 'DELETE') {
        IntelReport::delete($id);
        respond_json(['ok' => true]);
    }
    if ($method === 'POST' && $body['action'] === 'save') {
        respond_json(['report' => IntelReport::save($id, $body)]);
    }
    if ($method === 'POST' && $body['action'] === 'issue') {
        set_time_limit(120);
        respond_json(['issue' => array_diff_key(IntelReport::issue($id), ['paths' => 1])]);
    }
} catch (InvalidArgumentException $e) {
    respond_json(['error' => $e->getMessage()], 400);
} catch (PDOException $e) {
    throw $e;
} catch (RuntimeException $e) {
    respond_json(['error' => $e->getMessage()], 500); // disco pieno, permessi: chi scrive deve saperlo
}
respond_json(['error' => 'Richiesta non valida'], 400);
