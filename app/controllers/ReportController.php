<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\ActivityModel;
use App\Models\ReportModel;
use App\Services\HttpException;
use App\Services\Request;
use App\Services\Response;
use App\Services\Validator;

final class ReportController
{
    /** GET /api/reports/{type}?from=&to=&format=json|csv  (owner) */
    public static function show(Request $r, ?array $user): never
    {
        $type = $r->param('type');
        if (!in_array($type, ReportModel::TYPES, true)) {
            throw HttpException::notFound('Unknown report.');
        }
        $from = $r->q('from');
        $to = $r->q('to');
        foreach (['from' => $from, 'to' => $to] as $k => $v) {
            if ($v !== null && !Validator::isDate($v)) {
                throw HttpException::invalid("Enter a valid $k date (YYYY-MM-DD).");
            }
        }
        if ($from && $to && $from > $to) {
            throw HttpException::invalid('The From date must be on or before the To date.');
        }

        $report = ReportModel::build($type, $from, $to);
        $report['generated_at'] = (new \DateTimeImmutable('now'))->format('c');

        if ($r->q('format') === 'csv') {
            ActivityModel::log((int) $user['id'], 'REPORT_EXPORTED', 'report', null, 'Exported ' . $report['title'] . ' (CSV)', ['type' => $type], $r->ip());
            self::csv($report);
        }
        Response::json($report);
    }

    /** @param array<string,mixed> $report */
    private static function csv(array $report): never
    {
        $filename = sprintf('premier-%s-report-%s.csv', $report['type'], date('Y-m-d'));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");    // UTF-8 BOM so Excel opens it correctly

        fputcsv($out, [$report['title']], ',', '"', '');
        fputcsv($out, ['Generated', $report['generated_at']], ',', '"', '');
        if ($report['type'] !== 'alerts') {
            fputcsv($out, ['Date range', ($report['from'] ?: 'beginning') . ' to ' . ($report['to'] ?: 'today')], ',', '"', '');
        }
        fputcsv($out, [], ',', '"', '');

        $cols = $report['columns'];
        fputcsv($out, array_map(static fn ($c) => $c['label'], $cols), ',', '"', '');
        foreach ($report['rows'] as $row) {
            $line = [];
            foreach ($cols as $c) {
                $line[] = self::cell($row[$c['key']] ?? '');
            }
            fputcsv($out, $line, ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /** Neutralise spreadsheet formula injection (=, +, -, @ at the start of text). */
    private static function cell(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        $s = (string) $v;
        if ($s !== '' && !is_numeric($s) && strpbrk($s[0], "=+-@\t\r") !== false) {
            return "'" . $s;
        }
        return $s;
    }
}
