<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
class Listing {
    public static function text(string $name, int $max = 100): string {
        return mb_substr(trim((string)($_GET[$name] ?? '')), 0, $max);
    }
    public static function perPage(): int {
        $value = (int)($_GET['per_pagina'] ?? 25);
        return in_array($value, [25, 50, 100], true) ? $value : 25;
    }
    public static function page(): int {
        return max(1, (int)($_GET['pagina'] ?? 1));
    }
    public static function like(string $value): string {
        return '%' . addcslashes($value, '\\%_') . '%';
    }
    public static function options(PDO $pdo, string $table, string $column, string $where, array $params = []): array {
        $stmt = $pdo->prepare("SELECT DISTINCT $column AS valore FROM $table WHERE $where AND $column IS NOT NULL AND $column <> '' ORDER BY $column");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    private static function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
    public static function form(string $action, string $placeholder, array $values, array $filters, int $perPage, array $hidden = []): void {
        echo '<form method="GET" action="' . self::h($action) . '" class="listing-filters">';
        foreach ($hidden as $name => $value) {
            echo '<input type="hidden" name="' . self::h($name) . '" value="' . self::h($value) . '">';
        }
        echo '<label class="listing-search"><span>Cerca</span><input type="search" name="q" class="form-control" value="' . self::h($values['q'] ?? '') . '" placeholder="' . self::h($placeholder) . '"></label>';
        foreach ($filters as $filter) {
            $name = $filter['name'];
            echo '<label><span>' . self::h($filter['label']) . '</span><select name="' . self::h($name) . '" class="form-control">';
            echo '<option value="">Tutti</option>';
            foreach ($filter['options'] as $option) {
                $value = is_array($option) ? $option['value'] : $option;
                $label = is_array($option) ? $option['label'] : $option;
                echo '<option value="' . self::h($value) . '"' . (($values[$name] ?? '') === (string)$value ? ' selected' : '') . '>' . self::h($label) . '</option>';
            }
            echo '</select></label>';
        }
        echo '<label><span>Per pagina</span><select name="per_pagina" class="form-control">';
        foreach ([25, 50, 100] as $value) {
            echo '<option value="' . $value . '"' . ($perPage === $value ? ' selected' : '') . '>' . $value . '</option>';
        }
        echo '</select></label>';
        echo '<div class="listing-filter-actions"><button type="submit" class="btn">Filtra</button>';
        echo '<a class="btn btn-secondary" href="' . self::h($action . ($hidden ? '?' . http_build_query($hidden) : '')) . '">Azzera</a></div>';
        echo '</form>';
    }
    public static function pagination(string $action, array $params, int $page, int $totalPages, int $total, string $label): void {
        $params = array_filter($params, static fn($value) => $value !== '' && $value !== null);
        echo '<div class="listing-pagination">';
        echo '<span>' . number_format($total, 0, ',', '.') . ' ' . self::h($label) . ', pagina ' . $page . ' di ' . $totalPages . '</span>';
        echo '<div class="listing-page-actions">';
        if ($page > 1) {
            echo '<a class="btn btn-secondary" href="' . self::h($action . '?' . http_build_query(array_merge($params, ['pagina' => $page - 1]))) . '">Precedente</a>';
        }
        if ($page < $totalPages) {
            echo '<a class="btn btn-secondary" href="' . self::h($action . '?' . http_build_query(array_merge($params, ['pagina' => $page + 1]))) . '">Successiva</a>';
        }
        echo '</div></div>';
    }
}
