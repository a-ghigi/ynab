<?php

namespace App\Models\Concerns;

/**
 * Rows the user puts in order and can hide, through the `sort_order` and `hidden` columns
 * of the model's table.
 */
trait UserOrdered
{
    /** All rows in list order: visible ones first, then hidden ones. */
    abstract public function listOrdered(): array;

    /**
     * Moves a row up ($dir < 0) or down ($dir > 0) within its list (visible or hidden).
     */
    public function move(int $id, int $dir): void
    {
        $row = $this->find($id);
        if ($row === null) {
            return;
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], array_values(array_filter(
            $this->listOrdered(),
            static fn (array $r): bool => (bool) $r['hidden'] === (bool) $row['hidden'],
        )));
        foreach (self::reorder($ids, $id, $dir) as $i => $other) {
            $this->builder()->where('id', $other)->update(['sort_order' => $i + 1]);
        }
    }

    /** Hides or shows a row, putting it at the bottom of the list it goes to. */
    public function setHidden(int $id, bool $hidden): void
    {
        $max = $this->builder()->selectMax('sort_order', 'max')->where('hidden', (int) $hidden)->get()->getRowArray();
        $this->builder()->where('id', $id)->update(['hidden' => (int) $hidden, 'sort_order' => (int) ($max['max'] ?? 0) + 1]);
    }

    /**
     * The ids with $id swapped with its neighbour: the one above ($dir < 0) or below ($dir > 0).
     *
     * @param list<int> $ids in list order
     *
     * @return list<int>
     */
    public static function reorder(array $ids, int $id, int $dir): array
    {
        $ids = array_values($ids);
        $pos = array_search($id, $ids, true);
        if ($pos === false || $dir === 0) {
            return $ids;
        }
        $to = $pos + ($dir < 0 ? -1 : 1);
        if (! isset($ids[$to])) {
            return $ids;
        }
        [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];

        return $ids;
    }
}
