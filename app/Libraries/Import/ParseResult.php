<?php

namespace App\Libraries\Import;

final class ParseResult
{
    /**
     * @param list<StatementRow>  $rows
     * @param list<string>        $warnings
     * @param list<string>        $headers
     * @param list<list<mixed>>   $rawRows  first raw data rows (for previews)
     */
    public function __construct(
        public readonly array $rows,
        public readonly array $warnings,
        public readonly array $headers,
        public readonly array $rawRows,
    ) {
    }

    public function dateFrom(): ?string
    {
        return $this->rows === [] ? null : min(array_map(static fn (StatementRow $r) => $r->date, $this->rows));
    }

    public function dateTo(): ?string
    {
        return $this->rows === [] ? null : max(array_map(static fn (StatementRow $r) => $r->date, $this->rows));
    }

    /** Statement period: on the check date column when configured, else on the main date. */
    public function periodFrom(): ?string
    {
        return $this->rows === [] ? null : min(array_map(static fn (StatementRow $r) => $r->periodDate(), $this->rows));
    }

    public function periodTo(): ?string
    {
        return $this->rows === [] ? null : max(array_map(static fn (StatementRow $r) => $r->periodDate(), $this->rows));
    }
}
