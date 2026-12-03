<?php

namespace Skybot\Shiga;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

defined('ABSPATH') || exit;

function sheet_id_from_url($url) {
    if (!is_string($url)) {
        throw new RuntimeException('invalid_sheet_url');
    }
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (!preg_match('~\Ahttps://docs\.google\.com/spreadsheets/d/([A-Za-z0-9_-]{20,150})(?:/edit/?)?(?:\?[^\s#]*)?(?:\#[^\s]*)?\z~', $url, $matches)) {
        throw new RuntimeException('invalid_sheet_url');
    }
    return $matches[1];
}

function configured_sheet_id($key, array $destinations) {
    return $destinations[$key];
}

function sheet_destinations() {
    return array_replace(['production' => '', 'test' => ''], (array) get_option('skybot_shiga_sheet_destinations', []));
}

function destination($mode = null) {
    $mode = $mode ?? get_option('skybot_shiga_test_mode', []);
    $key = empty($mode['enabled']) ? 'production' : 'test';
    $destinations = sheet_destinations();
    $expected = configured_sheet_id($key, $destinations);
    if ($expected === '') {
        throw new RuntimeException('sheet_destination_not_configured');
    }
    return $expected;
}

function headers() {
    return ['收單日期', '姓名', '電話', '地址', 'Item Name', '數量/kg', '單價/KG', '費用', '黑貓單號回填', '訂單編號', '備註'];
}

function month_key($title) {
    if (!preg_match('/^(\d{4})年(\d{1,2})月(?:訂單資料|\(訂單資料\))$/u', $title, $parts)
        || (int) $parts[2] < 1 || (int) $parts[2] > 12) {
        return null;
    }
    return sprintf('%04d-%02d', $parts[1], $parts[2]);
}

function quoted_tab($title) {
    return "'" . str_replace("'", "''", $title) . "'";
}

function ensure_month($id, callable $api) {
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei'));
    $month = $now->format('Y-m');
    $previous = get_option('skybot_shiga_sync_month_check', []);
    if (($previous['month'] ?? '') === $month && ($previous['id'] ?? '') === $id
        && time() - (int) ($previous['at'] ?? 0) < 3600) {
        return;
    }

    $entries = $api('GET', '?fields=sheets.properties')['sheets'] ?? [];
    $current = [];
    $template = null;
    $used_ids = [];
    foreach ($entries as $entry) {
        $properties = $entry['properties'];
        $used_ids[] = $properties['sheetId'];
        if (month_key($properties['title']) === $month) {
            $current[] = $properties;
        }
        if ($properties['sheetId'] === 742555942) {
            $template = $properties;
        }
    }

    if (count($current) > 1) {
        throw new RuntimeException('multiple_month_tabs');
    }

    $source = $current[0] ?? $template;
    if (!$source) {
        throw new RuntimeException('month_template_missing');
    }

    $values = $api('GET', '/values/' . rawurlencode(quoted_tab($source['title']) . '!A1:K1'))['values'][0] ?? [];
    if (($values[9] ?? '') === '網站訂單編號') {
        $values[9] = '訂單編號';
    }
    if ($values !== headers()) {
        throw new RuntimeException('header_mismatch');
    }

    $title = $source['title'];
    if (!$current) {
        $title = $now->format('Y年m月') . '訂單資料';
        do {
            $new_id = random_int(100000, 2000000000);
        } while (in_array($new_id, $used_ids, true));
        $rows = $source['gridProperties']['rowCount'];
        $source_range = [
            'sheetId' => $source['sheetId'],
            'startRowIndex' => 0,
            'endRowIndex' => $rows,
            'startColumnIndex' => 0,
            'endColumnIndex' => 11,
        ];
        $destination = array_replace($source_range, ['sheetId' => $new_id]);
        $requests = [
            ['addSheet' => ['properties' => [
                'sheetId' => $new_id,
                'title' => $title,
                'index' => 0,
                'gridProperties' => ['rowCount' => $rows, 'columnCount' => 11, 'frozenRowCount' => 1],
            ]]],
            ['copyPaste' => ['source' => $source_range, 'destination' => $destination, 'pasteType' => 'PASTE_FORMAT']],
            ['copyPaste' => [
                'source' => array_replace($source_range, ['endRowIndex' => 1]),
                'destination' => array_replace($destination, ['endRowIndex' => 1]),
                'pasteType' => 'PASTE_VALUES',
            ]],
            ['repeatCell' => [
                'range' => array_replace($destination, ['startRowIndex' => 1, 'startColumnIndex' => 7, 'endColumnIndex' => 8]),
                'cell' => ['userEnteredValue' => ['formulaValue' => '=IF(OR(F2="",G2=""),"",F2*G2)']],
                'fields' => 'userEnteredValue',
            ]],
        ];
        $api('POST', ':batchUpdate', ['requests' => $requests]);
    }

    $settings = get_option('google_sheet_configs', []);
    if (destination() !== $id) {
        throw new RuntimeException('destination_changed');
    }
    $range = quoted_tab($title) . '!A:K';
    if (($settings['spreadsheet_id_shiga'] ?? '') === $id && ($settings['range_shiga'] ?? '') !== $range) {
        $settings['range_shiga'] = $range;
        update_option('google_sheet_configs', $settings);
    }
    update_option('skybot_shiga_monthly_status', [
        'checked_at' => $now->format(DATE_ATOM),
        'tab' => $title,
        'created' => !$current,
    ], false);
    update_option('skybot_shiga_sync_month_check', [
        'month' => $month,
        'id' => $id,
        'at' => time(),
    ], false);
}
