<?php

namespace App\Filament\Pages;

use App\Services\AuditLogger;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Read-only view of every database table, live: pick a table and page through
 * its rows. Encrypted values (phone numbers, parsed statement figures) are shown
 * decrypted, as elsewhere in the panel; secrets (password hashes, sign-in
 * tokens, authenticator secrets) are never shown. Opening a table is audited.
 */
class DatabaseBrowser extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Security';

    protected static ?string $navigationLabel = 'Database';

    protected static ?string $title = 'Database';

    protected static ?string $slug = 'database';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.database-browser';

    /** Columns whose values are never shown, in any table. */
    public const SECRET_COLUMNS = [
        'password', 'password_hash', 'remember_token', 'token', 'token_hash',
        'app_authentication_secret', 'app_authentication_recovery_codes',
    ];

    /** Laravel's encrypted payloads are base64 JSON starting {"iv": */
    private const ENCRYPTED_PREFIX = 'eyJpdiI6';

    #[Url(as: 'db')]
    public ?string $databaseTable = null;

    public function mount(): void
    {
        if (! in_array($this->databaseTable, $this->tableNames(), true)) {
            $this->databaseTable = in_array('users', $this->tableNames(), true) ? 'users' : ($this->tableNames()[0] ?? null);
        }

        $this->recordView();
    }

    public function updatedDatabaseTable(): void
    {
        if (! in_array($this->databaseTable, $this->tableNames(), true)) {
            $this->databaseTable = $this->tableNames()[0] ?? null;
        }

        // New table, new columns: start again from page 1, no search or sort
        $this->tableSearch = '';
        $this->tableSort = null;
        $this->resetTable();
        $this->recordView();
    }

    /** @return list<string> */
    public function tableNames(): array
    {
        return once(fn () => collect(Schema::getTables())
            ->pluck('name')
            ->unique()
            ->sort()
            ->values()
            ->all());
    }

    /** @return list<string> */
    private function columnNames(): array
    {
        return $this->databaseTable ? Schema::getColumnListing($this->databaseTable) : [];
    }

    public function rowCount(): int
    {
        return $this->databaseTable ? DB::table($this->databaseTable)->count() : 0;
    }

    public function table(Table $table): Table
    {
        $columns = $this->columnNames();

        return $table
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, int $page, int $recordsPerPage) => $this->rows($columns, $search, $sortColumn, $sortDirection, $page, $recordsPerPage))
            ->columns(array_map(fn (string $column) => $this->column($column), $columns))
            ->searchable()
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('No rows')
            ->emptyStateDescription('This table is empty, or nothing matches the search.');
    }

    private function column(string $column): TextColumn
    {
        $secret = in_array($column, self::SECRET_COLUMNS, true);

        return TextColumn::make($column)
            ->label($column)
            ->sortable(! $secret)
            ->placeholder($secret ? 'hidden' : 'null')
            ->limit(60)
            ->tooltip(fn ($state): ?string => is_string($state) && mb_strlen($state) > 60 ? $state : null)
            ->fontFamily('mono')
            ->size('xs');
    }

    /**
     * @param  list<string>  $columns
     */
    private function rows(array $columns, ?string $search, ?string $sortColumn, ?string $sortDirection, int $page, int $perPage): LengthAwarePaginator
    {
        if (! $this->databaseTable) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $visible = array_values(array_diff($columns, self::SECRET_COLUMNS));
        $query = DB::table($this->databaseTable);

        // Searches the stored text, so encrypted values can't be matched
        if (filled($search)) {
            $needle = '%'.mb_strtolower(trim($search)).'%';
            $query->where(function (Builder $where) use ($visible, $needle) {
                foreach ($visible as $column) {
                    $wrapped = $where->getGrammar()->wrap($column);
                    $where->orWhereRaw("LOWER(CAST({$wrapped} AS TEXT)) LIKE ?", [$needle]);
                }
            });
        }

        $total = (clone $query)->count();

        if ($sortColumn && in_array($sortColumn, $visible, true)) {
            $query->orderBy($sortColumn, $sortDirection === 'desc' ? 'desc' : 'asc');
        } elseif (in_array('created_at', $columns, true)) {
            $query->orderByDesc('created_at');
        } elseif ($columns !== []) {
            $query->orderBy($columns[0]);
        }

        $offset = ($page - 1) * $perPage;
        $items = $query->select($visible)->offset($offset)->limit($perPage)->get()
            ->values()
            ->mapWithKeys(fn (object $row, int $i) => [$offset + $i + 1 => $this->displayRow((array) $row)]);

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function displayRow(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_string($value) && str_starts_with($value, self::ENCRYPTED_PREFIX)) {
                try {
                    $value = Crypt::decryptString($value);
                } catch (DecryptException) {
                    // Not ours (or another key): show as stored
                }
            }

            $row[$column] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_resource($value) => '(binary)',
                default => $value,
            };
        }

        return $row;
    }

    private function recordView(): void
    {
        if ($this->databaseTable) {
            app(AuditLogger::class)->record('database.viewed', null, ['table' => $this->databaseTable]);
        }
    }

    public function getSubheading(): ?string
    {
        return $this->databaseTable
            ? Str::of(number_format($this->rowCount()))->append(' rows in ', $this->databaseTable, ' · live, read-only')->toString()
            : null;
    }
}
