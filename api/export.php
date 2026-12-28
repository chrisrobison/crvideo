<?php
// Analytics as CSV for a signed-in member of the channel's organization.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

try {
    Http::startSession();
    $csv = Metrics::csv(Metrics::report(Auth::requireUser(), $_GET['id'] ?? null, (string) ($_GET['period'] ?? 'weekly')));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="curtv-analytics.csv"');
    header('Cache-Control: no-store');
    echo $csv;
} catch (ApiError $e) {
    Http::json($e->status, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('curtv export: ' . $e);
    Http::json(500, ['error' => 'Internal error.']);
}
