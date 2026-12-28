<?php
/**
 * Shared helpers for exam tool toggles (Scientific Calculator & Nigerian 4-Figure Table).
 *
 * Uses the `show_four_figure_table` DB column when installed via
 * `database/add_four_figure_table.sql`, and automatically falls back to
 * `data/exam_tools.json` when the column has not been added yet so the
 * toggle works immediately on both local and online deployments.
 */

function examToolsHasColumn(mysqli $mysqli, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $safeCol = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    $res = $mysqli->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeCol}'");
    $cache[$key] = (bool)($res && $res->num_rows > 0);
    return $cache[$key];
}

function examToolsFallbackPath(): string {
    return dirname(__DIR__) . '/data/exam_tools.json';
}

function examToolsReadFallback(): array {
    $path = examToolsFallbackPath();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $decoded = $raw !== false ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function examToolsWriteFallback(array $data): bool {
    $path = examToolsFallbackPath();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX) !== false;
}

function examToolsGetFourFigure(mysqli $mysqli, string $scope, int $id): bool {
    if ($id <= 0) {
        return false;
    }
    $table = $scope === 'group' ? 'exam_groups' : 'exam_subjects';
    if (examToolsHasColumn($mysqli, $table, 'show_four_figure_table')) {
        $stmt = $mysqli->prepare("SELECT show_four_figure_table FROM `{$table}` WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return !empty($row['show_four_figure_table']);
        }
    }
    $data = examToolsReadFallback();
    return !empty($data[$scope . ':' . $id]);
}

function examToolsSetFourFigure(mysqli $mysqli, string $scope, int $id, bool $enabled): bool {
    if ($id <= 0) {
        return false;
    }
    $flag = $enabled ? 1 : 0;
    $table = $scope === 'group' ? 'exam_groups' : 'exam_subjects';
    if (examToolsHasColumn($mysqli, $table, 'show_four_figure_table')) {
        $stmt = $mysqli->prepare("UPDATE `{$table}` SET show_four_figure_table = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param('ii', $flag, $id);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        }
    }
    $data = examToolsReadFallback();
    if ($enabled) {
        $data[$scope . ':' . $id] = 1;
    } else {
        unset($data[$scope . ':' . $id]);
    }
    return examToolsWriteFallback($data);
}

/**
 * Check if any exam_subject in an exam has `show_calculator` or `show_four_figure_table` enabled.
 */
function examToolsGetExamFlags(mysqli $mysqli, int $examId): array {
    $calc = false;
    $fourFig = false;
    if ($examId <= 0) {
        return ['show_calculator' => false, 'show_four_figure_table' => false];
    }
    $stmt = $mysqli->prepare('SELECT id, show_calculator FROM exam_subjects WHERE exam_id = ?');
    if ($stmt) {
        $stmt->bind_param('i', $examId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            if (!empty($row['show_calculator'])) {
                $calc = true;
            }
            if (examToolsGetFourFigure($mysqli, 'subject', (int)$row['id'])) {
                $fourFig = true;
            }
        }
    }
    return ['show_calculator' => $calc, 'show_four_figure_table' => $fourFig];
}
