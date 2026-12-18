/**
 * Better Tinker — Context-Aware PHP & Laravel IntelliSense Engine
 *
 * Understands:
 *  1. Local `$variable` tracking & live type inference (`Model:User`, `Builder:User`,
 *     `Collection:User`, `QueryBuilder:users`, `Carbon`, `Class:MyService`, `Enum:...`)
 *     including `foreach ($users as $u)` and `->map(fn ($u) => ...)`!
 *  2. Static scope access `Model::`, `Enum::`, `Facade::`, `Service::` (triggers right on `::`)
 *  3. Object/Fluent chain access `$u->`, `User::query()->`, `collect()->`, `now()->` (triggers right on `->`)
 *  4. Smart string-literal contexts:
 *     - `where('`, `orderBy('`, `pluck('`, `select('`, `sum('` -> Model/Table columns!
 *     - `with('`, `load('`, `whereHas('`, `has('` -> Eloquent relations (including nested `posts.`)!
 *     - `DB::table('`, `Schema::getColumnListing('` -> Database table names!
 *     - `config('` -> Real Laravel config keys!
 *     - `route('` -> Real Laravel named routes!
 *  5. `use ...` namespace imports & automatic `use` insertion for project classes (`App\Services\*`, etc.)
 *  6. Fuzzy, prefix, and camelCase/snake_case matching (e.g. `wNN` -> `whereNotNull`, `tRS` -> `toRawSql`)
 */
(() => {
  'use strict';

  const ELOQUENT_BUILDER_METHODS = [
    { name: 'query', insert: 'query()', sig: '(): Builder', detail: 'Start Eloquent query', returns: 'builder' },
    { name: 'where', insert: "where('')", cursorBack: 2, sig: '($column, $op = null, $val = null)', detail: 'Add WHERE clause', returns: 'builder' },
    { name: 'orWhere', insert: "orWhere('')", cursorBack: 2, sig: '($column, $op = null, $val = null)', detail: 'Add OR WHERE clause', returns: 'builder' },
    { name: 'whereIn', insert: "whereIn('', [])", cursorBack: 6, sig: '($column, array $values)', detail: 'WHERE column IN (...)', returns: 'builder' },
    { name: 'whereNotIn', insert: "whereNotIn('', [])", cursorBack: 6, sig: '($column, array $values)', detail: 'WHERE column NOT IN (...)', returns: 'builder' },
    { name: 'whereNull', insert: "whereNull('')", cursorBack: 2, sig: '($column)', detail: 'WHERE column IS NULL', returns: 'builder' },
    { name: 'whereNotNull', insert: "whereNotNull('')", cursorBack: 2, sig: '($column)', detail: 'WHERE column IS NOT NULL', returns: 'builder' },
    { name: 'whereBetween', insert: "whereBetween('', [])", cursorBack: 6, sig: '($column, array $range)', detail: 'WHERE BETWEEN', returns: 'builder' },
    { name: 'whereDate', insert: "whereDate('', '')", cursorBack: 6, sig: '($column, $date)', detail: 'Compare date part', returns: 'builder' },
    { name: 'whereHas', insert: "whereHas('')", cursorBack: 2, sig: '($relation, ?Closure $cb = null)', detail: 'Filter by relation existence', returns: 'builder' },
    { name: 'doesntHave', insert: "doesntHave('')", cursorBack: 2, sig: '($relation)', detail: 'Filter where relation missing', returns: 'builder' },
    { name: 'with', insert: "with('')", cursorBack: 2, sig: '($relations)', detail: 'Eager load relations', returns: 'builder' },
    { name: 'withCount', insert: "withCount('')", cursorBack: 2, sig: '($relations)', detail: 'Count related models', returns: 'builder' },
    { name: 'select', insert: "select([''])", cursorBack: 3, sig: '(array|string $columns)', detail: 'Select specific columns', returns: 'builder' },
    { name: 'orderBy', insert: "orderBy('')", cursorBack: 2, sig: '($column, $dir = "asc")', detail: 'Sort query results', returns: 'builder' },
    { name: 'orderByDesc', insert: "orderByDesc('')", cursorBack: 2, sig: '($column)', detail: 'Sort descending', returns: 'builder' },
    { name: 'latest', insert: 'latest()', sig: '(?string $column = "created_at")', detail: 'Newest records first', returns: 'builder' },
    { name: 'oldest', insert: 'oldest()', sig: '(?string $column = "created_at")', detail: 'Oldest records first', returns: 'builder' },
    { name: 'limit', insert: 'limit(10)', cursorBack: 1, sig: '(int $value)', detail: 'Limit result count', returns: 'builder' },
    { name: 'take', insert: 'take(10)', cursorBack: 1, sig: '(int $value)', detail: 'Alias for limit()', returns: 'builder' },
    { name: 'skip', insert: 'skip(0)', cursorBack: 1, sig: '(int $value)', detail: 'Offset rows', returns: 'builder' },
    { name: 'first', insert: 'first()', sig: '(): ?Model', detail: 'Execute & get first model', returns: 'model' },
    { name: 'firstOrFail', insert: 'firstOrFail()', sig: '(): Model', detail: 'First model or throw', returns: 'model' },
    { name: 'find', insert: 'find(1)', cursorBack: 1, sig: '($id): ?Model', detail: 'Find model by primary key', returns: 'model' },
    { name: 'findOrFail', insert: 'findOrFail(1)', cursorBack: 1, sig: '($id): Model', detail: 'Find by key or throw', returns: 'model' },
    { name: 'get', insert: 'get()', sig: '(): Collection', detail: 'Execute & get Collection', returns: 'collection' },
    { name: 'all', insert: 'all()', staticOnly: true, sig: '(): Collection', detail: 'Fetch all models', returns: 'collection' },
    { name: 'pluck', insert: "pluck('')", cursorBack: 2, sig: '($column, ?$key = null): Collection', detail: 'Pluck single column values', returns: 'collection' },
    { name: 'value', insert: "value('')", cursorBack: 2, sig: '($column): mixed', detail: 'Single column from first row' },
    { name: 'count', insert: 'count()', sig: '(): int', detail: 'Count matching rows' },
    { name: 'exists', insert: 'exists()', sig: '(): bool', detail: 'Check if any row matches' },
    { name: 'sum', insert: "sum('')", cursorBack: 2, sig: '($column): number', detail: 'Sum column values' },
    { name: 'avg', insert: "avg('')", cursorBack: 2, sig: '($column): number', detail: 'Average column value' },
    { name: 'max', insert: "max('')", cursorBack: 2, sig: '($column): mixed', detail: 'Maximum column value' },
    { name: 'min', insert: "min('')", cursorBack: 2, sig: '($column): mixed', detail: 'Minimum column value' },
    { name: 'create', insert: 'create([])', cursorBack: 2, sig: '(array $attributes): Model', detail: 'Insert & return new Model', returns: 'model' },
    { name: 'update', insert: 'update([])', cursorBack: 2, sig: '(array $values): int', detail: 'Mass update matching rows' },
    { name: 'delete', insert: 'delete()', sig: '(): int', detail: 'Delete matching rows' },
    { name: 'paginate', insert: 'paginate(15)', cursorBack: 1, sig: '(int $perPage = 15)', detail: 'Paginate results' },
    { name: 'toRawSql', insert: 'toRawSql()', sig: '(): string', detail: 'SQL with bound values' },
    { name: 'toSql', insert: 'toSql()', sig: '(): string', detail: 'Parameterized SQL string' },
    { name: 'dd', insert: 'dd()', sig: '(): never', detail: 'Dump query & halt' },
    { name: 'dump', insert: 'dump()', sig: '(): static', detail: 'Dump query & continue', returns: 'builder' },
    { name: 'factory', insert: 'factory()', staticOnly: true, sig: '($count = null): Factory', detail: 'Model factory instance' }
  ];

  const MODEL_INSTANCE_METHODS = [
    { name: 'toArray', insert: 'toArray()', sig: '(): array', detail: 'Convert model & loaded relations to array' },
    { name: 'toJson', insert: 'toJson()', sig: '(): string', detail: 'Serialize model to JSON' },
    { name: 'getAttributes', insert: 'getAttributes()', sig: '(): array', detail: 'Raw model attributes array' },
    { name: 'only', insert: "only([''])", cursorBack: 3, sig: '(array $attributes): array', detail: 'Subset of model attributes' },
    { name: 'load', insert: "load('')", cursorBack: 2, sig: '($relations): static', detail: 'Lazy eager-load relations' },
    { name: 'loadMissing', insert: "loadMissing('')", cursorBack: 2, sig: '($relations): static', detail: 'Load relations if not loaded' },
    { name: 'loadCount', insert: "loadCount('')", cursorBack: 2, sig: '($relations): static', detail: 'Count related records' },
    { name: 'update', insert: 'update([])', cursorBack: 2, sig: '(array $attributes): bool', detail: 'Update model in database' },
    { name: 'fill', insert: 'fill([])', cursorBack: 2, sig: '(array $attributes): static', detail: 'Fill fillable attributes' },
    { name: 'save', insert: 'save()', sig: '(): bool', detail: 'Persist model changes' },
    { name: 'delete', insert: 'delete()', sig: '(): ?bool', detail: 'Delete model from DB' },
    { name: 'fresh', insert: 'fresh()', sig: '($with = []): ?static', detail: 'Reload fresh instance from DB' },
    { name: 'refresh', insert: 'refresh()', sig: '(): static', detail: 'Refresh model in-place' },
    { name: 'replicate', insert: 'replicate()', sig: '(): static', detail: 'Clone model without primary key' },
    { name: 'isDirty', insert: 'isDirty()', sig: '(?$attributes = null): bool', detail: 'Check unsaved modifications' },
    { name: 'getDirty', insert: 'getDirty()', sig: '(): array', detail: 'Get modified attributes' },
    { name: 'getKey', insert: 'getKey()', sig: '(): mixed', detail: 'Primary key value' }
  ];

  const COLLECTION_METHODS = [
    { name: 'map', insert: 'map(fn ($item) => $item)', cursorBack: 6, sig: '(callable $cb): Collection', detail: 'Transform each item' },
    { name: 'filter', insert: 'filter(fn ($item) => true)', cursorBack: 5, sig: '(?callable $cb): Collection', detail: 'Keep matching items' },
    { name: 'reject', insert: 'reject(fn ($item) => false)', cursorBack: 6, sig: '(callable $cb): Collection', detail: 'Remove matching items' },
    { name: 'each', insert: 'each(fn ($item) => null)', cursorBack: 5, sig: '(callable $cb): static', detail: 'Iterate over items' },
    { name: 'pluck', insert: "pluck('')", cursorBack: 2, sig: '($value, ?$key = null): Collection', detail: 'Extract field from items' },
    { name: 'where', insert: "where('', )", cursorBack: 4, sig: '($key, $op, $val = null): Collection', detail: 'Filter items by key/value' },
    { name: 'whereIn', insert: "whereIn('', [])", cursorBack: 6, sig: '($key, $values): Collection', detail: 'Filter items by key in list' },
    { name: 'first', insert: 'first()', sig: '(?callable $cb = null): mixed', detail: 'First element in collection' },
    { name: 'last', insert: 'last()', sig: '(?callable $cb = null): mixed', detail: 'Last element in collection' },
    { name: 'count', insert: 'count()', sig: '(): int', detail: 'Number of items' },
    { name: 'sum', insert: "sum('')", cursorBack: 2, sig: '(?$key = null): number', detail: 'Sum values' },
    { name: 'avg', insert: "avg('')", cursorBack: 2, sig: '(?$key = null): number', detail: 'Average value' },
    { name: 'groupBy', insert: "groupBy('')", cursorBack: 2, sig: '($groupBy): Collection', detail: 'Group items by key' },
    { name: 'keyBy', insert: "keyBy('')", cursorBack: 2, sig: '($keyBy): Collection', detail: 'Index items by key' },
    { name: 'sortBy', insert: "sortBy('')", cursorBack: 2, sig: '($callback): Collection', detail: 'Sort ascending' },
    { name: 'sortByDesc', insert: "sortByDesc('')", cursorBack: 2, sig: '($callback): Collection', detail: 'Sort descending' },
    { name: 'unique', insert: 'unique()', sig: '(?$key = null): Collection', detail: 'Unique items' },
    { name: 'values', insert: 'values()', sig: '(): Collection', detail: 'Reset keys to 0..N' },
    { name: 'keys', insert: 'keys()', sig: '(): Collection', detail: 'All collection keys' },
    { name: 'flatten', insert: 'flatten()', sig: '(int $depth = INF): Collection', detail: 'Flatten nested arrays' },
    { name: 'collapse', insert: 'collapse()', sig: '(): Collection', detail: 'Collapse array of arrays' },
    { name: 'chunk', insert: 'chunk(50)', cursorBack: 1, sig: '(int $size): Collection', detail: 'Split into chunks' },
    { name: 'take', insert: 'take(5)', cursorBack: 1, sig: '(int $limit): Collection', detail: 'Take first N items' },
    { name: 'isEmpty', insert: 'isEmpty()', sig: '(): bool', detail: 'True if empty' },
    { name: 'isNotEmpty', insert: 'isNotEmpty()', sig: '(): bool', detail: 'True if not empty' },
    { name: 'contains', insert: 'contains()', cursorBack: 1, sig: '($key, $val = null): bool', detail: 'Check item membership' },
    { name: 'implode', insert: "implode(', ')", cursorBack: 2, sig: '($value, ?$glue = null): string', detail: 'Join items into string' },
    { name: 'toArray', insert: 'toArray()', sig: '(): array', detail: 'Convert recursively to array' },
    { name: 'all', insert: 'all()', sig: '(): array', detail: 'Underlying raw PHP array' },
    { name: 'toJson', insert: 'toJson()', sig: '(): string', detail: 'Serialize to JSON' },
    { name: 'dd', insert: 'dd()', sig: '(): never', detail: 'Dump & halt' },
    { name: 'dump', insert: 'dump()', sig: '(): static', detail: 'Dump & continue' }
  ];

  const CARBON_METHODS = [
    { name: 'toDateTimeString', insert: 'toDateTimeString()', sig: '(): string', detail: 'YYYY-MM-DD HH:MM:SS' },
    { name: 'toDateString', insert: 'toDateString()', sig: '(): string', detail: 'YYYY-MM-DD' },
    { name: 'toIso8601String', insert: 'toIso8601String()', sig: '(): string', detail: 'ISO-8601 timestamp' },
    { name: 'format', insert: "format('Y-m-d H:i:s')", cursorBack: 2, sig: '(string $format): string', detail: 'Format date' },
    { name: 'addDays', insert: 'addDays(1)', cursorBack: 1, sig: '(int $value): static', detail: 'Add N days' },
    { name: 'subDays', insert: 'subDays(1)', cursorBack: 1, sig: '(int $value): static', detail: 'Subtract N days' },
    { name: 'addHours', insert: 'addHours(1)', cursorBack: 1, sig: '(int $value): static', detail: 'Add N hours' },
    { name: 'subHours', insert: 'subHours(1)', cursorBack: 1, sig: '(int $value): static', detail: 'Subtract N hours' },
    { name: 'addMinutes', insert: 'addMinutes(15)', cursorBack: 1, sig: '(int $value): static', detail: 'Add N minutes' },
    { name: 'startOfDay', insert: 'startOfDay()', sig: '(): static', detail: '00:00:00 of day' },
    { name: 'endOfDay', insert: 'endOfDay()', sig: '(): static', detail: '23:59:59 of day' },
    { name: 'startOfMonth', insert: 'startOfMonth()', sig: '(): static', detail: 'First day of month' },
    { name: 'endOfMonth', insert: 'endOfMonth()', sig: '(): static', detail: 'Last day of month' },
    { name: 'diffForHumans', insert: 'diffForHumans()', sig: '(): string', detail: 'Human readable difference' },
    { name: 'diffInDays', insert: 'diffInDays()', cursorBack: 1, sig: '(Carbon $dt): float', detail: 'Difference in days' },
    { name: 'isPast', insert: 'isPast()', sig: '(): bool', detail: 'True if in the past' },
    { name: 'isFuture', insert: 'isFuture()', sig: '(): bool', detail: 'True if in the future' },
    { name: 'isToday', insert: 'isToday()', sig: '(): bool', detail: 'True if today' },
    { name: 'timestamp', insert: 'timestamp', sig: 'int', detail: 'Unix epoch seconds', kind: 'Property' }
  ];

  const PHP_CONSTRUCTS = [
    { label: 'echo', insert: 'echo ', kind: 'Keyword', sig: '(string ...$expressions): void', detail: 'Output one or more strings', boost: 40 },
    { label: 'print', insert: 'print ', kind: 'Keyword', sig: '(string $expression): int', detail: 'Output a string', boost: 28 },
    { label: 'isset', insert: 'isset()', cursorBack: 1, kind: 'Keyword', sig: '(mixed $var, mixed ...$vars): bool', detail: 'Check if variable is set and not null', boost: 35 },
    { label: 'empty', insert: 'empty()', cursorBack: 1, kind: 'Keyword', sig: '(mixed $var): bool', detail: 'Check if variable is empty', boost: 35 },
    { label: 'unset', insert: 'unset()', cursorBack: 1, kind: 'Keyword', sig: '(mixed $var): void', detail: 'Unset variable', boost: 25 },
    { label: 'return', insert: 'return ', kind: 'Keyword', detail: 'Return value from script/function', boost: 35 },
    { label: 'throw', insert: 'throw new \\RuntimeException()', cursorBack: 1, kind: 'Keyword', detail: 'Throw an exception', boost: 25 },
    { label: 'die', insert: 'die()', cursorBack: 1, kind: 'Keyword', sig: '(string|int $status = 0): never', detail: 'Terminate execution', boost: 20 },
    { label: 'exit', insert: 'exit()', cursorBack: 1, kind: 'Keyword', sig: '(string|int $status = 0): never', detail: 'Terminate execution', boost: 20 },
    { label: 'foreach', insert: 'foreach ($items as $item) {\n    \n}', cursorBack: 2, kind: 'Keyword', detail: 'Iterate over array/collection', boost: 35 },
    { label: 'for', insert: 'for ($i = 0; $i < 10; $i++) {\n    \n}', cursorBack: 2, kind: 'Keyword', detail: 'For loop', boost: 22 },
    { label: 'while', insert: 'while () {\n    \n}', cursorBack: 6, kind: 'Keyword', detail: 'While loop', boost: 20 },
    { label: 'if', insert: 'if () {\n    \n}', cursorBack: 6, kind: 'Keyword', detail: 'Conditional branch', boost: 30 },
    { label: 'match', insert: 'match ($val) {\n    default => null,\n}', cursorBack: 19, kind: 'Keyword', detail: 'PHP 8 match expression', boost: 30 },
    { label: 'try', insert: 'try {\n    \n} catch (\\Throwable $e) {\n    \n}', cursorBack: 29, kind: 'Keyword', detail: 'Try / catch block', boost: 28 },
    { label: 'fn', insert: 'fn ($x) => $x', cursorBack: 2, kind: 'Keyword', detail: 'Short arrow function', boost: 32 },
    { label: 'function', insert: 'function () {\n    \n}', cursorBack: 6, kind: 'Keyword', detail: 'Anonymous or named function', boost: 25 },
    { label: 'new', insert: 'new ', kind: 'Keyword', detail: 'Instantiate a class', boost: 32 },
    { label: 'clone', insert: 'clone ', kind: 'Keyword', detail: 'Clone an object', boost: 18 },
    { label: 'instanceof', insert: 'instanceof ', kind: 'Keyword', detail: 'Check object type', boost: 20 },
    { label: 'require_once', insert: "require_once '';", cursorBack: 2, kind: 'Keyword', detail: 'Include file once', boost: 18 },
    { label: 'true', insert: 'true', kind: 'Const', detail: 'Boolean true', boost: 22 },
    { label: 'false', insert: 'false', kind: 'Const', detail: 'Boolean false', boost: 22 },
    { label: 'null', insert: 'null', kind: 'Const', detail: 'Null value', boost: 22 }
  ];

  const GLOBAL_HELPERS = [
    { label: 'collect', insert: 'collect([])', cursorBack: 2, kind: 'Function', sig: '($value = []): Collection', detail: 'Create Laravel Collection' },
    { label: 'now', insert: 'now()', kind: 'Function', sig: '(?$tz = null): Carbon', detail: 'Current Carbon timestamp' },
    { label: 'today', insert: 'today()', kind: 'Function', sig: '(?$tz = null): Carbon', detail: 'Today at 00:00:00' },
    { label: 'config', insert: "config('')", cursorBack: 2, kind: 'Function', sig: '(string $key, $default = null)', detail: 'Get configuration value' },
    { label: 'env', insert: "env('')", cursorBack: 2, kind: 'Function', sig: '(string $key, $default = null)', detail: 'Get environment variable' },
    { label: 'app', insert: 'app()', cursorBack: 1, kind: 'Function', sig: '(?string $abstract = null)', detail: 'Resolve from container' },
    { label: 'resolve', insert: 'resolve()', cursorBack: 1, kind: 'Function', sig: '(string $name)', detail: 'Resolve service instance' },
    { label: 'route', insert: "route('')", cursorBack: 2, kind: 'Function', sig: '(string $name, $params = [])', detail: 'Generate URL for named route' },
    { label: 'url', insert: "url('')", cursorBack: 2, kind: 'Function', sig: '(string $path = "")', detail: 'Generate application URL' },
    { label: 'dump', insert: 'dump()', cursorBack: 1, kind: 'Function', sig: '(mixed ...$vars)', detail: 'Inspect variable' },
    { label: 'dd', insert: 'dd()', cursorBack: 1, kind: 'Function', sig: '(mixed ...$vars): never', detail: 'Dump variable and halt' },
    { label: 'logger', insert: "logger('')", cursorBack: 2, kind: 'Function', sig: '(?string $message = null)', detail: 'Log debug message' },
    { label: 'filled', insert: 'filled()', cursorBack: 1, kind: 'Function', sig: '(mixed $value): bool', detail: 'Not null / not empty' },
    { label: 'blank', insert: 'blank()', cursorBack: 1, kind: 'Function', sig: '(mixed $value): bool', detail: 'Check if blank' },
    { label: 'auth', insert: 'auth()', kind: 'Function', sig: '(?string $guard = null)', detail: 'Auth guard instance' },
    { label: 'request', insert: 'request()', kind: 'Function', sig: '(?string $key = null)', detail: 'Current HTTP request' },
    { label: 'session', insert: "session('')", cursorBack: 2, kind: 'Function', sig: '($key = null, $default = null)', detail: 'Read/write session' },
    { label: 'cache', insert: "cache('')", cursorBack: 2, kind: 'Function', sig: '($key = null, $default = null)', detail: 'Cache store helper' },
    { label: 'str', insert: "str('')", cursorBack: 2, kind: 'Function', sig: '(?string $string = null): Stringable', detail: 'Fluent Stringable helper' },
    { label: 'view', insert: "view('')", cursorBack: 2, kind: 'Function', sig: '(string $view, array $data = [])', detail: 'Render Blade view' },
    { label: 'response', insert: 'response()->json([])', cursorBack: 2, kind: 'Function', sig: '($content = "", int $status = 200)', detail: 'HTTP response factory' },
    { label: 'abort', insert: 'abort(404)', cursorBack: 1, kind: 'Function', sig: '(int $code, string $message = "")', detail: 'Throw HTTP exception' },
    { label: 'abort_if', insert: 'abort_if(false, 404)', kind: 'Function', sig: '(bool $boolean, int $code)', detail: 'Conditional abort' },
    { label: 'throw_if', insert: "throw_if(false, \\RuntimeException::class, '')", cursorBack: 2, kind: 'Function', sig: '($condition, $exception)', detail: 'Throw if truthy' },
    { label: 'tap', insert: 'tap($value, fn ($v) => null)', kind: 'Function', sig: '($value, ?callable $cb = null)', detail: 'Tap value and return it' },
    { label: 'rescue', insert: 'rescue(fn () => null)', kind: 'Function', sig: '(callable $cb, $rescue = null)', detail: 'Catch exception & return fallback' },
    { label: 'bcrypt', insert: "bcrypt('')", cursorBack: 2, kind: 'Function', sig: '(string $value): string', detail: 'Hash password' },
    { label: 'data_get', insert: "data_get($target, '')", cursorBack: 2, kind: 'Function', sig: '($target, $key, $default = null)', detail: 'Dot-notation getter' },
    { label: 'retry', insert: 'retry(3, fn () => null, 100)', kind: 'Function', sig: '(int $times, callable $cb, int $sleepMs = 0)', detail: 'Retry callback' },
    { label: 'array_map', insert: 'array_map(fn ($x) => $x, )', cursorBack: 1, kind: 'PHP', sig: '(?callable $cb, array $arr): array', detail: 'Map array elements' },
    { label: 'array_filter', insert: 'array_filter(, fn ($x) => true)', cursorBack: 19, kind: 'PHP', sig: '(array $arr, ?callable $cb): array', detail: 'Filter array' },
    { label: 'array_sum', insert: 'array_sum()', cursorBack: 1, kind: 'PHP', sig: '(array $arr): int|float', detail: 'Sum array values' },
    { label: 'array_keys', insert: 'array_keys()', cursorBack: 1, kind: 'PHP', sig: '(array $arr): array', detail: 'Get array keys' },
    { label: 'array_values', insert: 'array_values()', cursorBack: 1, kind: 'PHP', sig: '(array $arr): array', detail: 'Reindex array values' },
    { label: 'array_unique', insert: 'array_unique()', cursorBack: 1, kind: 'PHP', sig: '(array $arr): array', detail: 'Deduplicate array' },
    { label: 'array_merge', insert: 'array_merge()', cursorBack: 1, kind: 'PHP', sig: '(array ...$arrays): array', detail: 'Merge arrays' },
    { label: 'count', insert: 'count()', cursorBack: 1, kind: 'PHP', sig: '(Countable|array $v): int', detail: 'Count elements' },
    { label: 'json_encode', insert: 'json_encode(, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)', cursorBack: 45, kind: 'PHP', sig: '(mixed $val, int $flags = 0)', detail: 'Encode JSON' },
    { label: 'json_decode', insert: 'json_decode(, true)', cursorBack: 7, kind: 'PHP', sig: '(string $json, ?bool $assoc = null)', detail: 'Decode JSON' },
    { label: 'explode', insert: "explode(',', )", cursorBack: 1, kind: 'PHP', sig: '(string $sep, string $str): array', detail: 'Split string' },
    { label: 'implode', insert: "implode(', ', )", cursorBack: 1, kind: 'PHP', sig: '(string $sep, array $arr): string', detail: 'Join array' },
    { label: 'sprintf', insert: "sprintf('%s', )", cursorBack: 1, kind: 'PHP', sig: '(string $fmt, mixed ...$vals)', detail: 'Formatted string' },
    { label: 'str_contains', insert: "str_contains(, '')", cursorBack: 5, kind: 'PHP', sig: '(string $haystack, string $needle): bool', detail: 'Substring check' },
    { label: 'preg_match', insert: "preg_match('//', )", cursorBack: 4, kind: 'PHP', sig: '(string $pattern, string $subject)', detail: 'Regex match' }
  ];

  const DEFAULT_FACADE_METHODS = {
    DB: {
      table: "('users')",
      select: "('SELECT 1')",
      statement: "('')",
      transaction: '(fn () => null)',
      beginTransaction: '()',
      commit: '()',
      rollBack: '()',
      raw: "('COUNT(*)')"
    },
    Cache: {
      get: "('key')",
      put: "('key', $value, 3600)",
      remember: "('key', 3600, fn () => null)",
      forget: "('key')",
      has: "('key')",
      flush: '()'
    },
    Http: {
      get: "('https://')",
      post: "('https://', [])",
      withToken: "('token')",
      withHeaders: '([])',
      acceptJson: '()',
      timeout: '(10)'
    },
    Str: {
      uuid: '()',
      ulid: '()',
      slug: "('')",
      headline: "('')",
      camel: "('')",
      snake: "('')",
      studly: "('')",
      plural: "('')",
      singular: "('')",
      random: '(16)',
      limit: "('', 50)"
    },
    Arr: {
      get: "($array, 'key')",
      only: "($array, [''])",
      except: "($array, [''])",
      pluck: "($array, '')",
      flatten: '($array)',
      wrap: '($value)'
    },
    Schema: {
      getColumnListing: "('users')",
      getColumns: "('users')",
      hasTable: "('users')",
      hasColumn: "('users', 'email')"
    },
    Storage: {
      disk: "('public')",
      get: "('path.txt')",
      put: "('path.txt', $contents)",
      exists: "('path.txt')",
      files: "('')"
    },
    Hash: {
      make: "('password')",
      check: "('plain', $hashed)"
    },
    Auth: {
      user: '()',
      id: '()',
      loginUsingId: '(1)'
    },
    Artisan: {
      call: "('optimize:clear')",
      output: '()'
    },
    Route: {
      getRoutes: '()',
      currentRouteName: '()',
      has: "('')"
    },
    Log: {
      info: "('')",
      warning: "('')",
      error: "('')",
      debug: "('')"
    },
    Queue: {
      size: "('default')",
      push: '(new \\stdClass())'
    },
    Validator: {
      make: '($data, $rules)'
    }
  };

  const BUILTIN_CLASS_METHODS = {
    Throwable: [
      { name: 'getMessage', insert: 'getMessage()', sig: '(): string', detail: 'Exception message' },
      { name: 'getCode', insert: 'getCode()', sig: '(): int|string', detail: 'Exception code' },
      { name: 'getFile', insert: 'getFile()', sig: '(): string', detail: 'File path' },
      { name: 'getLine', insert: 'getLine()', sig: '(): int', detail: 'Line number' },
      { name: 'getTrace', insert: 'getTrace()', sig: '(): array', detail: 'Stack trace array' },
      { name: 'getTraceAsString', insert: 'getTraceAsString()', sig: '(): string', detail: 'Formatted stack trace' },
      { name: 'getPrevious', insert: 'getPrevious()', sig: '(): ?Throwable', detail: 'Previous exception' }
    ],
    PDO: [
      { name: 'prepare', insert: "prepare('')", cursorBack: 2, sig: '(string $query): PDOStatement', detail: 'Prepare SQL statement' },
      { name: 'query', insert: "query('')", cursorBack: 2, sig: '(string $query): PDOStatement', detail: 'Execute SQL query' },
      { name: 'exec', insert: "exec('')", cursorBack: 2, sig: '(string $statement): int', detail: 'Execute SQL statement' },
      { name: 'beginTransaction', insert: 'beginTransaction()', sig: '(): bool', detail: 'Start transaction' },
      { name: 'commit', insert: 'commit()', sig: '(): bool', detail: 'Commit transaction' },
      { name: 'rollBack', insert: 'rollBack()', sig: '(): bool', detail: 'Roll back transaction' },
      { name: 'lastInsertId', insert: 'lastInsertId()', sig: '(?string $name = null): string', detail: 'Last inserted ID' }
    ],
    SplFileInfo: [
      { name: 'getFilename', insert: 'getFilename()', sig: '(): string', detail: 'Base filename' },
      { name: 'getPathname', insert: 'getPathname()', sig: '(): string', detail: 'Full file path' },
      { name: 'getRealPath', insert: 'getRealPath()', sig: '(): string|false', detail: 'Canonicalized path' },
      { name: 'getExtension', insert: 'getExtension()', sig: '(): string', detail: 'File extension' },
      { name: 'getSize', insert: 'getSize()', sig: '(): int|false', detail: 'Size in bytes' },
      { name: 'isFile', insert: 'isFile()', sig: '(): bool', detail: 'True if regular file' },
      { name: 'isDir', insert: 'isDir()', sig: '(): bool', detail: 'True if directory' }
    ]
  };
  BUILTIN_CLASS_METHODS.Exception = BUILTIN_CLASS_METHODS.Throwable;
  BUILTIN_CLASS_METHODS.RuntimeException = BUILTIN_CLASS_METHODS.Throwable;
  BUILTIN_CLASS_METHODS.InvalidArgumentException = BUILTIN_CLASS_METHODS.Throwable;
  BUILTIN_CLASS_METHODS.Error = BUILTIN_CLASS_METHODS.Throwable;

  const COLUMN_STRING_FUNCS = new Set([
    'where', 'orWhere', 'whereIn', 'whereNotIn', 'whereNull', 'whereNotNull',
    'whereBetween', 'whereDate', 'whereMonth', 'whereYear', 'whereColumn',
    'orderBy', 'orderByDesc', 'latest', 'oldest', 'pluck', 'value',
    'sum', 'avg', 'max', 'min', 'groupBy', 'select', 'addSelect', 'only'
  ]);

  const RELATION_STRING_FUNCS = new Set([
    'with', 'withCount', 'without', 'load', 'loadMissing', 'loadCount',
    'has', 'orHas', 'doesntHave', 'whereHas', 'orWhereHas', 'whereDoesntHave'
  ]);

  // ---------------------------------------------------------------------------
  // Fuzzy, CamelCase & Boundary Scorer (Higher = Better, 0 = No match)
  // ---------------------------------------------------------------------------
  function scoreMatch(candidate, query) {
    if (!query) return 100;
    const cand = String(candidate);
    const q = String(query);
    const candLow = cand.toLowerCase();
    const qLow = q.toLowerCase();

    if (cand === q) return 1000;
    if (candLow === qLow) return 950;
    if (cand.startsWith(q)) return 900 - Math.min(80, cand.length - q.length);
    if (candLow.startsWith(qLow)) return 850 - Math.min(80, cand.length - q.length);

    // CamelCase / snake_case initials match: e.g. `wNN` -> `whereNotNull`, `u_i` / `ui` -> `user_id`
    const boundaries = cand[0] + cand.slice(1).replace(/[a-z0-9]/g, (ch, idx) => {
      const prev = cand[idx];
      return (prev === '_' || prev === ':' || prev === '.') ? ch : '';
    });
    if (boundaries.toLowerCase().startsWith(qLow)) {
      return 780 - Math.min(60, cand.length);
    }

    const subIdx = candLow.indexOf(qLow);
    if (subIdx !== -1) {
      return 650 - subIdx * 8 - Math.min(50, cand.length);
    }

    // Subsequence fuzzy match (all query chars appear in order)
    let qi = 0;
    let gaps = 0;
    for (let ci = 0; ci < candLow.length && qi < qLow.length; ci++) {
      if (candLow[ci] === qLow[qi]) {
        qi++;
      } else if (qi > 0) {
        gaps++;
      }
    }
    if (qi === qLow.length && gaps <= 8) {
      return 420 - gaps * 18;
    }

    return 0;
  }

  // ---------------------------------------------------------------------------
  // Lightweight Buffer Type Inferencer
  // ---------------------------------------------------------------------------
  // getCompletions runs on every keystroke: re-indexing the whole project and
  // re-scanning the buffer each time is wasted work. Both results are pure, so
  // cache them until the introspection snapshot or the buffer actually changes.
  let cachedIndexSource = null;
  let cachedIndexMap = null;
  let cachedVarCode = null;
  let cachedVarIndexMap = null;
  let cachedVarResult = null;

  function buildIndexes(intro) {
    if (cachedIndexSource === intro && cachedIndexMap) {
      return cachedIndexMap;
    }

    const modelsByName = new Map();
    const modelsByTable = new Map();
    for (const m of (intro.models || [])) {
      modelsByName.set(m.short, m);
      if (m.table) modelsByTable.set(m.table, m);
    }

    const enumsByName = new Map();
    for (const en of (intro.enums || [])) {
      enumsByName.set(en.short, en);
    }

    const classesByName = new Map();
    for (const cl of (intro.classes || [])) {
      classesByName.set(cl.short, cl);
    }

    cachedIndexSource = intro;
    cachedIndexMap = { modelsByName, modelsByTable, enumsByName, classesByName };
    return cachedIndexMap;
  }

  function inferChainExpressionType(expr, varTypes, idxMap) {
    const clean = expr.trim().replace(/^return\s+/, '');
    if (!clean) return null;

    // Direct variable `$u`
    if (/^\$[A-Za-z_][A-Za-z0-9_]*$/.test(clean)) {
      return varTypes.get(clean) || null;
    }

    // `now()` / `today()` / `Carbon::...`
    if (/^(now|today)\s*\(/.test(clean) || /^\\?Carbon(::|\\)/.test(clean)) {
      return { kind: 'Carbon' };
    }

    // `collect(...)`
    if (/^collect\s*\(/.test(clean)) {
      return { kind: 'Collection', model: null };
    }

    // `DB::table('users')`
    const dbTableMatch = clean.match(/^\\?DB::table\(\s*['"]([A-Za-z0-9_]+)['"]\s*\)/);
    if (dbTableMatch) {
      const tbl = dbTableMatch[1];
      const linkedModel = idxMap.modelsByTable.get(tbl)?.short || null;
      if (/\->(get|pluck)\s*\(\s*\)\s*$/.test(clean)) {
        return { kind: 'Collection', model: linkedModel };
      }
      if (/\->(first|find)\s*\([^)]*\)\s*$/.test(clean)) {
        return linkedModel ? { kind: 'Model', model: linkedModel } : { kind: 'Object' };
      }
      return { kind: 'QueryBuilder', table: tbl, model: linkedModel };
    }

    // `app(MyService::class)` / `resolve(MyService::class)` / `new MyService(...)`
    const appMakeMatch = clean.match(/^(?:app|resolve)\(\s*\\?(?:[A-Za-z0-9_]+\\)*([A-Za-z_][A-Za-z0-9_]*)::class\s*\)/)
      || clean.match(/^new\s+\\?(?:[A-Za-z0-9_]+\\)*([A-Za-z_][A-Za-z0-9_]*)\s*\(/);
    if (appMakeMatch) {
      const clsName = appMakeMatch[1];
      if (idxMap.modelsByName.has(clsName)) return { kind: 'Model', model: clsName };
      if (idxMap.classesByName.has(clsName)) return { kind: 'Class', className: clsName };
      if (clsName === 'Carbon' || clsName === 'DateTime' || clsName === 'DateTimeImmutable') return { kind: 'Carbon' };
      if (BUILTIN_CLASS_METHODS[clsName]) return { kind: 'BuiltinClass', className: clsName };
    }

    // Model static chain: `User::...` or `\App\Models\User::...`
    const staticStart = clean.match(/^\\?(?:App\\Models\\)?([A-Za-z_][A-Za-z0-9_]*)::(.*)$/s);
    if (staticStart) {
      const rootCls = staticStart[1];
      const tail = staticStart[2];
      if (idxMap.modelsByName.has(rootCls)) {
        return resolveModelTailType(rootCls, tail, idxMap);
      }
      if (idxMap.enumsByName.has(rootCls)) {
        return { kind: 'Enum', enumName: rootCls };
      }
      if (idxMap.classesByName.has(rootCls)) {
        return { kind: 'Class', className: rootCls };
      }
    }

    // Direct Model / Class reference: `User` or `\App\Models\User`
    const directModelMatch = clean.match(/^\\?(?:App\\Models\\)?([A-Za-z_][A-Za-z0-9_]*)$/);
    if (directModelMatch) {
      const cls = directModelMatch[1];
      if (idxMap.modelsByName.has(cls)) return { kind: 'Model', model: cls };
      if (idxMap.classesByName.has(cls)) return { kind: 'Class', className: cls };
    }

    // Variable chain: `$var->foo()->bar` or `$var?->foo()->bar`
    const varChain = clean.match(/^(\$[A-Za-z_][A-Za-z0-9_]*)\s*\??->(.*)$/s);
    if (varChain) {
      const baseType = varTypes.get(varChain[1]);
      if (baseType?.kind === 'Model' && baseType.model) {
        const mInfo = idxMap.modelsByName.get(baseType.model);
        const relMatch = varChain[2].match(/^([A-Za-z_][A-Za-z0-9_]*)(\s*\(\s*\))?(?:\s*\??->(.*))?$/s);
        if (relMatch && mInfo) {
          const member = relMatch[1];
          const isMethodCall = Boolean(relMatch[2]);
          const restTail = relMatch[3] || '';
          const targetModel = mInfo.relation_targets?.[member] || null;
          if ((mInfo.relations || []).includes(member)) {
            if (!isMethodCall && !restTail) {
              return { kind: 'Collection', model: targetModel };
            }
            if (isMethodCall && targetModel) {
              return resolveModelTailType(targetModel, restTail, idxMap);
            }
          }
        }
      }
      if (baseType?.kind === 'Builder' && baseType.model) {
        return resolveModelTailType(baseType.model, varChain[2], idxMap);
      }
      if (baseType?.kind === 'Collection') {
        if (/^(first|last)\s*\(/.test(varChain[2]) && baseType.model) {
          return { kind: 'Model', model: baseType.model };
        }
        return baseType;
      }
    }

    return null;
  }

  function resolveModelTailType(modelShort, tail, idxMap) {
    const cleanTail = tail.trim();
    if (/\b(all|get)\s*\(\s*\)\s*$/.test(cleanTail)) {
      return { kind: 'Collection', model: modelShort };
    }
    if (/\bpluck\s*\([^)]*\)\s*$/.test(cleanTail)) {
      return { kind: 'Collection', model: null };
    }
    if (/\b(first|firstOrFail|find|findOrFail|create|firstOrCreate|updateOrCreate)\s*\([^)]*\)\s*$/.test(cleanTail)) {
      return { kind: 'Model', model: modelShort };
    }
    return { kind: 'Builder', model: modelShort };
  }

  function inferVariablesInCode(fullCode, idxMap) {
    if (cachedVarCode === fullCode && cachedVarIndexMap === idxMap && cachedVarResult) {
      return cachedVarResult;
    }

    const varTypes = new Map();
    const allVars = new Set();

    // Collect every variable token in buffer
    const varRegex = /\$[A-Za-z_][A-Za-z0-9_]*/g;
    let vm;
    while ((vm = varRegex.exec(fullCode)) !== null) {
      if (!vm[0].startsWith('$__bt_')) {
        allVars.add(vm[0]);
      }
    }

    // Pass 1: Direct assignments `$var = EXPR;`
    const assignRegex = /(\$[A-Za-z_][A-Za-z0-9_]*)\s*=\s*([^;]+);/g;
    let am;
    while ((am = assignRegex.exec(fullCode)) !== null) {
      const vName = am[1];
      const rhs = am[2].trim();
      const t = inferChainExpressionType(rhs, varTypes, idxMap);
      if (t) varTypes.set(vName, t);
    }

    // Pass 2: `foreach ($items as $item)` or `foreach ($items as $k => $item)`
    const foreachRegex = /foreach\s*\(\s*(\$[A-Za-z_][A-Za-z0-9_]*)\s+as\s+(?:\$[A-Za-z_][A-Za-z0-9_]*\s*=>\s*)?(\$[A-Za-z_][A-Za-z0-9_]*)\s*\)/g;
    let fm;
    while ((fm = foreachRegex.exec(fullCode)) !== null) {
      const srcType = varTypes.get(fm[1]);
      if (srcType?.model) {
        varTypes.set(fm[2], { kind: 'Model', model: srcType.model });
      }
    }

    // Pass 3: Collection callbacks `$users->map(fn ($u) => ...)` / `->filter(function ($u)`
    const cbRegex = /(\$[A-Za-z_][A-Za-z0-9_]*)->(?:map|filter|reject|each|first|sortBy)\s*\(\s*(?:fn|function)\s*\(\s*(?:[A-Za-z0-9_\\?]+\s+)?(\$[A-Za-z_][A-Za-z0-9_]*)/g;
    let cm;
    while ((cm = cbRegex.exec(fullCode)) !== null) {
      const srcType = varTypes.get(cm[1]);
      if (srcType?.model) {
        varTypes.set(cm[2], { kind: 'Model', model: srcType.model });
      }
    }

    // Pass 4: `catch (\Throwable $e)` / `catch (Exception $e)`
    const catchRegex = /catch\s*\(\s*\\?(?:[A-Za-z0-9_]+\\)*([A-Za-z_][A-Za-z0-9_]*)\s+(\$[A-Za-z_][A-Za-z0-9_]*)\s*\)/g;
    let exm;
    while ((exm = catchRegex.exec(fullCode)) !== null) {
      if (BUILTIN_CLASS_METHODS[exm[1]]) {
        varTypes.set(exm[2], { kind: 'BuiltinClass', className: exm[1] });
      }
    }

    cachedVarCode = fullCode;
    cachedVarIndexMap = idxMap;
    cachedVarResult = { allVars, varTypes };
    return cachedVarResult;
  }

  // ---------------------------------------------------------------------------
  // Code Context Scanner (Comment & String Literal Tracker)
  // ---------------------------------------------------------------------------
  function getCodeContextAt(code, offset) {
    let inSingle = false;
    let inDouble = false;
    let inLineComment = false;
    let inBlockComment = false;

    for (let i = 0; i < offset; i++) {
      const ch = code[i];
      const next = i + 1 < offset ? code[i + 1] : '';

      if (inLineComment) {
        if (ch === '\n') {
          inLineComment = false;
        }
        continue;
      }

      if (inBlockComment) {
        if (ch === '*' && next === '/') {
          inBlockComment = false;
          i++; // skip /
        }
        continue;
      }

      if (inSingle) {
        if (ch === '\'') {
          let backslashes = 0;
          let k = i - 1;
          while (k >= 0 && code[k] === '\\') {
            backslashes++;
            k--;
          }
          if (backslashes % 2 === 0) {
            inSingle = false;
          }
        }
        continue;
      }

      if (inDouble) {
        if (ch === '"') {
          let backslashes = 0;
          let k = i - 1;
          while (k >= 0 && code[k] === '\\') {
            backslashes++;
            k--;
          }
          if (backslashes % 2 === 0) {
            inDouble = false;
          }
        }
        continue;
      }

      if (ch === '/' && next === '/') {
        inLineComment = true;
        i++;
      } else if (ch === '#') {
        inLineComment = true;
      } else if (ch === '/' && next === '*') {
        inBlockComment = true;
        i++;
      } else if (ch === '\'') {
        inSingle = true;
      } else if (ch === '"') {
        inDouble = true;
      }
    }

    return {
      inString: inSingle || inDouble,
      inSingle,
      inDouble,
      inComment: inLineComment || inBlockComment
    };
  }

  // ---------------------------------------------------------------------------
  // Main Completion Resolver
  // ---------------------------------------------------------------------------
  function getCompletions({ fullCode, cursorOffset, introspection, phpSymbols, forceOpen }) {
    const intro = introspection || {};
    const builtinPhp = phpSymbols || { functions: [], classes: [], constants: [] };
    const idxMap = buildIndexes(intro);
    const { allVars, varTypes } = inferVariablesInCode(fullCode, idxMap);

    const before = fullCode.slice(0, cursorOffset);
    const currentLine = before.split('\n').pop() || '';

    const codeCtx = getCodeContextAt(fullCode, cursorOffset);

    // Do not auto-pop inside comments (single-line //, # or block /* ... */) unless forced
    if (!forceOpen && (codeCtx.inComment || /^\s*(\/\/|#)/.test(currentLine))) {
      return null;
    }

    // -------------------------------------------------------------------------
    // 0. PHP Open Tags (`<`, `<?`, `<?p`, `<?ph`, `<?=`)
    // -------------------------------------------------------------------------
    if (!codeCtx.inString) {
      const openTagMatch = before.match(/(<\?(?:p(?:h(?:p)?)?|=)?)$/i)
        || (/^\s*<$/.test(currentLine) ? before.match(/(<)$/) : null);
      if (openTagMatch) {
        const typed = openTagMatch[1];
        if (!forceOpen && typed.toLowerCase() === '<?php') {
          return null;
        }
        const replaceStart = cursorOffset - typed.length;
        const tagCandidates = [
          { label: '<?php', insert: '<?php\n\n', kind: 'Tag', detail: 'PHP open tag', boost: 100 },
          { label: '<?=', insert: '<?= ', kind: 'Tag', detail: 'PHP short echo tag', boost: 40 }
        ];
        return rankAndSlice(tagCandidates, typed, [replaceStart, cursorOffset]);
      }
    }

    // -------------------------------------------------------------------------
    // 1. `use Namespace\Class` import line
    // -------------------------------------------------------------------------
    const useMatch = currentLine.match(/^\s*use\s+([A-Za-z0-9_\\]*)$/);
    if (useMatch) {
      const query = useMatch[1];
      const replaceStart = cursorOffset - query.length;
      const candidates = [];

      for (const m of (intro.models || [])) {
        candidates.push({ label: m.fqcn, insert: `${m.fqcn};`, kind: 'Model', detail: m.table || 'Eloquent Model' });
      }
      for (const en of (intro.enums || [])) {
        candidates.push({ label: en.fqcn, insert: `${en.fqcn};`, kind: 'Enum', detail: 'Enum' });
      }
      for (const cl of (intro.classes || [])) {
        candidates.push({ label: cl.fqcn, insert: `${cl.fqcn};`, kind: cl.kind || 'Class', detail: 'Project class' });
      }
      for (const f of ['DB', 'Cache', 'Http', 'Schema', 'Storage', 'Auth', 'Hash', 'Queue', 'Artisan', 'Route', 'Event', 'Mail', 'Log']) {
        const fq = `Illuminate\\Support\\Facades\\${f}`;
        candidates.push({ label: fq, insert: `${fq};`, kind: 'Facade', detail: 'Laravel Facade' });
      }
      candidates.push(
        { label: 'Illuminate\\Support\\Str', insert: 'Illuminate\\Support\\Str;', kind: 'Helper', detail: 'String helper' },
        { label: 'Illuminate\\Support\\Arr', insert: 'Illuminate\\Support\\Arr;', kind: 'Helper', detail: 'Array helper' },
        { label: 'Carbon\\Carbon', insert: 'Carbon\\Carbon;', kind: 'Class', detail: 'DateTime library' }
      );

      return rankAndSlice(candidates, query, [replaceStart, cursorOffset]);
    }

    // -------------------------------------------------------------------------
    // 2. Smart String-Literal Contexts (`where('`, `with('`, `config('`, `route('`, `table('`)
    // -------------------------------------------------------------------------
    const quoteCtx = currentLine.match(/([A-Za-z_][A-Za-z0-9_]*)\s*\(\s*(?:\[\s*)?(['"])([A-Za-z0-9_.*-]*)$/);
    if (quoteCtx) {
      const fnName = quoteCtx[1];
      const strQuery = quoteCtx[3];
      const replaceStart = cursorOffset - strQuery.length;

      // Determine chain owner across multi-line chains, assignments, and ?->
      const fnOffsetInBefore = before.length - quoteCtx[0].length;
      const rawPrefix = before.slice(0, fnOffsetInBefore).replace(/(?:\?->|->|::)\s*$/, '');
      const chainPrefix = extractTrailingExpression(rawPrefix);
      const ownerType = inferChainExpressionType(chainPrefix, varTypes, idxMap);

      // 2a. `config('app.name')`
      if (fnName === 'config') {
        const keys = (intro.config_keys || ['app.name', 'app.env', 'app.url', 'database.default', 'cache.default', 'queue.default']);
        const items = keys.map((k) => ({ label: k, insert: k, kind: 'Config', detail: 'config key' }));
        return rankAndSlice(items, strQuery, [replaceStart, cursorOffset]);
      }

      // 2b. `route('...')`
      if (fnName === 'route' && Array.isArray(intro.routes) && intro.routes.length > 0) {
        const items = intro.routes.map((r) => ({ label: r, insert: r, kind: 'Route', detail: 'named route' }));
        return rankAndSlice(items, strQuery, [replaceStart, cursorOffset]);
      }

      // 2c. `DB::table('...')` / `Schema::getColumnListing('...')` / `hasTable('...')`
      if (['table', 'getColumnListing', 'getColumns', 'hasTable', 'hasColumn'].includes(fnName)) {
        const tables = (intro.tables || []);
        if (tables.length > 0) {
          const items = tables.map((t) => ({ label: t, insert: t, kind: 'Table', detail: 'database table' }));
          return rankAndSlice(items, strQuery, [replaceStart, cursorOffset]);
        }
      }

      // 2d. Relation names inside `with('...')`, `whereHas('...')`, `load('...')`
      if (RELATION_STRING_FUNCS.has(fnName) && ownerType?.model) {
        const mInfo = idxMap.modelsByName.get(ownerType.model);
        if (mInfo) {
          // Support nested dot relations `posts.comments`
          if (strQuery.includes('.')) {
            const parts = strQuery.split('.');
            const relPrefix = parts[0];
            const subQuery = parts.slice(1).join('.');
            const subModelName = mInfo.relation_targets?.[relPrefix];
            const subModel = subModelName ? idxMap.modelsByName.get(subModelName) : null;
            if (subModel) {
              const items = (subModel.relations || []).map((r) => ({
                label: `${relPrefix}.${r}`,
                insert: `${relPrefix}.${r}`,
                kind: 'Relation',
                detail: `${subModel.short}.${r}()`
              }));
              return rankAndSlice(items, strQuery, [replaceStart, cursorOffset]);
            }
          }

          const items = (mInfo.relations || []).map((r) => ({
            label: r,
            insert: r,
            kind: 'Relation',
            detail: mInfo.relation_targets?.[r] ? `→ ${mInfo.relation_targets[r]}` : `${mInfo.short} relation`
          }));
          return rankAndSlice(items, strQuery, [replaceStart, cursorOffset]);
        }
      }

      // 2e. Column names inside `where('...')`, `orderBy('...')`, `pluck('...')`, etc.
      if (COLUMN_STRING_FUNCS.has(fnName)) {
        const targetModel = ownerType?.model
          ? idxMap.modelsByName.get(ownerType.model)
          : (ownerType?.table ? idxMap.modelsByTable.get(ownerType.table) : null);

        if (targetModel) {
          const items = (targetModel.columns || []).map((c) => ({
            label: c,
            insert: c,
            kind: 'Column',
            detail: targetModel.column_types?.[c] || `${targetModel.table || targetModel.short}`
          }));
          return rankAndSlice(items, strQuery, [replaceStart, cursorOffset]);
        }
      }
    }

    // -------------------------------------------------------------------------
    // Guard: Prevent arbitrary completions inside string literals
    // -------------------------------------------------------------------------
    // If the cursor is currently inside a string literal and Section 2 did not match
    // a known smart string context (config/route/table/relation/column),
    // do NOT leak general functions, classes, or keywords into the string!
    // Exception: Variable interpolation inside double-quoted strings (e.g. "$user").
    if (codeCtx.inString) {
      if (codeCtx.inDouble) {
        const varMatch = before.match(/(\$[A-Za-z0-9_]*)$/);
        if (varMatch) {
          const vQuery = varMatch[1];
          const replaceStart = cursorOffset - vQuery.length;
          const items = [];
          for (const v of allVars) {
            if (v === vQuery) continue;
            const t = varTypes.get(v);
            const typeDesc = t ? (t.model ? `${t.kind}<${t.model}>` : (t.className || t.kind)) : 'local var';
            items.push({
              label: v,
              insert: v,
              kind: 'Variable',
              detail: typeDesc,
              boost: t ? 30 : 10
            });
          }
          if (items.length > 0) {
            return rankAndSlice(items, vQuery, [replaceStart, cursorOffset]);
          }
        }
      }

      return null;
    }

    // -------------------------------------------------------------------------
    // 3. Static Scope Resolution `ClassName::` (Triggers immediately on `::`!)
    // -------------------------------------------------------------------------
    const staticCtx = before.match(/\\?(?:([A-Za-z0-9_\\]+)\\)?([A-Za-z_][A-Za-z0-9_]*)::([A-Za-z0-9_]*)$/);
    if (staticCtx) {
      const classShort = staticCtx[2];
      const memberQuery = staticCtx[3] || '';
      const replaceStart = cursorOffset - memberQuery.length;
      const items = [];

      // 3a. Eloquent Model static access `User::`
      if (idxMap.modelsByName.has(classShort)) {
        const mInfo = idxMap.modelsByName.get(classShort);
        for (const sc of (mInfo.scopes || [])) {
          const sName = typeof sc === 'string' ? sc : sc.name;
          const sSig = typeof sc === 'object' && sc.sig ? sc.sig : '()';
          items.push({
            label: sName,
            insert: `${sName}()`,
            cursorBack: sSig !== '()' ? 1 : 0,
            kind: 'Scope',
            sig: sSig,
            detail: `${classShort} scope`,
            boost: 40
          });
        }
        for (const cm of (mInfo.methods || [])) {
          if (cm.static) {
            items.push({
              label: cm.name,
              insert: `${cm.name}()`,
              cursorBack: cm.sig !== '()' ? 1 : 0,
              kind: 'Method',
              sig: cm.sig,
              detail: classShort,
              boost: 35
            });
          }
        }
        for (const bm of ELOQUENT_BUILDER_METHODS) {
          items.push({
            label: bm.name,
            insert: bm.insert,
            cursorBack: bm.cursorBack || 0,
            kind: 'Eloquent',
            sig: bm.sig,
            detail: bm.detail
          });
        }
        items.push({ label: 'class', insert: 'class', kind: 'Const', detail: mInfo.fqcn });
        return rankAndSlice(items, memberQuery, [replaceStart, cursorOffset]);
      }

      // 3b. PHP Enum cases `OrderStatus::`
      if (idxMap.enumsByName.has(classShort)) {
        const en = idxMap.enumsByName.get(classShort);
        for (const c of (en.cases || [])) {
          items.push({
            label: c.name,
            insert: c.name,
            kind: 'Enum',
            detail: c.value !== null && c.value !== undefined ? `= ${JSON.stringify(c.value)}` : en.short,
            boost: 50
          });
        }
        items.push(
          { label: 'cases', insert: 'cases()', kind: 'Method', sig: '(): array', detail: 'All enum cases' },
          { label: 'from', insert: 'from()', cursorBack: 1, kind: 'Method', sig: '(int|string $val): static', detail: 'Backed enum from value' },
          { label: 'tryFrom', insert: 'tryFrom()', cursorBack: 1, kind: 'Method', sig: '(int|string $val): ?static', detail: 'Nullable backed lookup' },
          { label: 'class', insert: 'class', kind: 'Const', detail: en.fqcn }
        );
        return rankAndSlice(items, memberQuery, [replaceStart, cursorOffset]);
      }

      // 3c. Project custom class static methods
      if (idxMap.classesByName.has(classShort)) {
        const cl = idxMap.classesByName.get(classShort);
        for (const m of (cl.methods || [])) {
          if (m.static) {
            items.push({
              label: m.name,
              insert: `${m.name}()`,
              cursorBack: m.sig !== '()' ? 1 : 0,
              kind: 'Method',
              sig: m.sig,
              detail: cl.short
            });
          }
        }
        items.push({ label: 'class', insert: 'class', kind: 'Const', detail: cl.fqcn });
        return rankAndSlice(items, memberQuery, [replaceStart, cursorOffset]);
      }

      // 3d. Carbon static methods
      if (classShort === 'Carbon') {
        items.push(
          { label: 'now', insert: 'now()', kind: 'Date', sig: '(?$tz = null): Carbon', detail: 'Current timestamp', boost: 40 },
          { label: 'today', insert: 'today()', kind: 'Date', sig: '(): Carbon', detail: 'Start of today', boost: 35 },
          { label: 'yesterday', insert: 'yesterday()', kind: 'Date', sig: '(): Carbon', detail: 'Yesterday' },
          { label: 'tomorrow', insert: 'tomorrow()', kind: 'Date', sig: '(): Carbon', detail: 'Tomorrow' },
          { label: 'parse', insert: "parse('')", cursorBack: 2, kind: 'Date', sig: '(string $time): Carbon', detail: 'Parse date string', boost: 35 },
          { label: 'createFromFormat', insert: "createFromFormat('Y-m-d', '')", cursorBack: 2, kind: 'Date', sig: '(string $fmt, string $time)', detail: 'Parse exact format' }
        );
      }

      // 3e. Reflected or default Laravel Facades (`DB::`, `Str::`, `Cache::`, `Http::`, etc.)
      const defaults = DEFAULT_FACADE_METHODS[classShort] || {};
      for (const [mName, callTpl] of Object.entries(defaults)) {
        const back = callTpl.includes("''") ? callTpl.length - callTpl.indexOf("''") - 1 : (callTpl === '()' ? 0 : 1);
        items.push({
          label: mName,
          insert: `${mName}${callTpl}`,
          cursorBack: back,
          kind: 'Facade',
          sig: callTpl,
          detail: classShort,
          boost: 30
        });
      }

      const reflected = intro.facades?.[classShort] || {};
      for (const [mName, sig] of Object.entries(reflected)) {
        if (defaults[mName]) continue;
        items.push({
          label: mName,
          insert: `${mName}()`,
          cursorBack: sig !== '()' ? 1 : 0,
          kind: 'Method',
          sig,
          detail: classShort
        });
      }

      items.push({ label: 'class', insert: 'class', kind: 'Const', detail: `${classShort}::class` });
      return rankAndSlice(items, memberQuery, [replaceStart, cursorOffset]);
    }

    // -------------------------------------------------------------------------
    // 4. Object / Chain Arrow `->` (Triggers immediately when typing `->`!)
    // -------------------------------------------------------------------------
    const arrowIdx = currentLine.lastIndexOf('->');
    if (arrowIdx !== -1) {
      const afterArrow = currentLine.slice(arrowIdx + 2);
      if (/^[A-Za-z0-9_]*$/.test(afterArrow)) {
        const propQuery = afterArrow;
        const replaceStart = cursorOffset - propQuery.length;

        // Extract expression preceding `->` (handling multi-line chains!)
        const beforeArrowTotal = before.slice(0, before.length - propQuery.length - 2);
        const chainExpr = extractTrailingExpression(beforeArrowTotal);
        const exprType = inferChainExpressionType(chainExpr, varTypes, idxMap);
        const items = [];

        if (exprType?.kind === 'Model' && idxMap.modelsByName.has(exprType.model)) {
          const m = idxMap.modelsByName.get(exprType.model);
          for (const col of (m.columns || [])) {
            items.push({
              label: col,
              insert: col,
              kind: 'Column',
              detail: m.column_types?.[col] || `${m.short} attribute`,
              boost: 55
            });
          }
          for (const acc of (m.accessors || [])) {
            items.push({
              label: acc,
              insert: acc,
              kind: 'Accessor',
              detail: `${m.short} computed`,
              boost: 50
            });
          }
          for (const rel of (m.relations || [])) {
            const target = m.relation_targets?.[rel];
            items.push({
              label: rel,
              insert: rel,
              kind: 'Relation',
              detail: target ? `Collection<${target}>` : 'Loaded relation',
              boost: 45
            });
            items.push({
              label: `${rel}()`,
              insert: `${rel}()`,
              kind: 'Relation',
              sig: '(): Relation',
              detail: target ? `Query ${target}` : 'Relation builder',
              boost: 42
            });
          }
          for (const cm of (m.methods || [])) {
            if (!cm.static) {
              items.push({
                label: cm.name,
                insert: `${cm.name}()`,
                cursorBack: cm.sig !== '()' ? 1 : 0,
                kind: 'Method',
                sig: cm.sig,
                detail: m.short,
                boost: 38
              });
            }
          }
          for (const im of MODEL_INSTANCE_METHODS) {
            items.push({
              label: im.name,
              insert: im.insert,
              cursorBack: im.cursorBack || 0,
              kind: 'Model',
              sig: im.sig,
              detail: im.detail
            });
          }
          return rankAndSlice(items, propQuery, [replaceStart, cursorOffset]);
        }

        if ((exprType?.kind === 'Builder' || exprType?.kind === 'QueryBuilder')) {
          const m = exprType.model ? idxMap.modelsByName.get(exprType.model) : null;
          if (m) {
            for (const sc of (m.scopes || [])) {
              const sName = typeof sc === 'string' ? sc : sc.name;
              const sSig = typeof sc === 'object' && sc.sig ? sc.sig : '()';
              items.push({
                label: sName,
                insert: `${sName}()`,
                cursorBack: sSig !== '()' ? 1 : 0,
                kind: 'Scope',
                sig: sSig,
                detail: `${m.short} scope`,
                boost: 45
              });
            }
          }
          for (const bm of ELOQUENT_BUILDER_METHODS) {
            if (bm.staticOnly) continue;
            items.push({
              label: bm.name,
              insert: bm.insert,
              cursorBack: bm.cursorBack || 0,
              kind: 'Query',
              sig: bm.sig,
              detail: bm.detail
            });
          }
          return rankAndSlice(items, propQuery, [replaceStart, cursorOffset]);
        }

        if (exprType?.kind === 'Collection') {
          for (const cm of COLLECTION_METHODS) {
            items.push({
              label: cm.name,
              insert: cm.insert,
              cursorBack: cm.cursorBack || 0,
              kind: 'Collection',
              sig: cm.sig,
              detail: cm.detail
            });
          }
          return rankAndSlice(items, propQuery, [replaceStart, cursorOffset]);
        }

        if (exprType?.kind === 'Carbon') {
          for (const dm of CARBON_METHODS) {
            items.push({
              label: dm.name,
              insert: dm.insert,
              cursorBack: dm.cursorBack || 0,
              kind: dm.kind || 'Date',
              sig: dm.sig,
              detail: dm.detail
            });
          }
          return rankAndSlice(items, propQuery, [replaceStart, cursorOffset]);
        }

        if (exprType?.kind === 'Class' && idxMap.classesByName.has(exprType.className)) {
          const cl = idxMap.classesByName.get(exprType.className);
          for (const m of (cl.methods || [])) {
            if (!m.static) {
              items.push({
                label: m.name,
                insert: `${m.name}()`,
                cursorBack: m.sig !== '()' ? 1 : 0,
                kind: 'Method',
                sig: m.sig,
                detail: cl.short
              });
            }
          }
          return rankAndSlice(items, propQuery, [replaceStart, cursorOffset]);
        }

        if (exprType?.kind === 'BuiltinClass' && BUILTIN_CLASS_METHODS[exprType.className]) {
          for (const bm of BUILTIN_CLASS_METHODS[exprType.className]) {
            items.push({
              label: bm.name,
              insert: bm.insert,
              cursorBack: bm.cursorBack || 0,
              kind: 'Method',
              sig: bm.sig,
              detail: exprType.className
            });
          }
          return rankAndSlice(items, propQuery, [replaceStart, cursorOffset]);
        }

        // Unknown receiver fallback: combine most useful Model + Builder + Collection methods
        const fallbackMap = new Map();
        for (const list of [ELOQUENT_BUILDER_METHODS, COLLECTION_METHODS, MODEL_INSTANCE_METHODS, CARBON_METHODS]) {
          for (const item of list) {
            if (!item.staticOnly && !fallbackMap.has(item.name)) {
              fallbackMap.set(item.name, {
                label: item.name,
                insert: item.insert,
                cursorBack: item.cursorBack || 0,
                kind: 'Method',
                sig: item.sig,
                detail: item.detail
              });
            }
          }
        }
        return rankAndSlice([...fallbackMap.values()], propQuery, [replaceStart, cursorOffset]);
      }
    }

    // -------------------------------------------------------------------------
    // 5. Variable Completion `$...` (Triggers right on `$`!)
    // -------------------------------------------------------------------------
    const varMatch = before.match(/(\$[A-Za-z0-9_]*)$/);
    if (varMatch) {
      const vQuery = varMatch[1];
      const replaceStart = cursorOffset - vQuery.length;
      const items = [];
      for (const v of allVars) {
        if (v === vQuery) continue;
        const t = varTypes.get(v);
        const typeDesc = t ? (t.model ? `${t.kind}<${t.model}>` : (t.className || t.kind)) : 'local var';
        items.push({
          label: v,
          insert: v,
          kind: 'Variable',
          detail: typeDesc,
          boost: t ? 30 : 10
        });
      }
      return rankAndSlice(items, vQuery, [replaceStart, cursorOffset]);
    }

    // -------------------------------------------------------------------------
    // 6. General Identifier: Models, Enums, Facades, Project Classes & Helpers
    // -------------------------------------------------------------------------
    const wordMatch = before.match(/([A-Za-z_][A-Za-z0-9_]*)$/);
    const word = wordMatch ? wordMatch[1] : '';

    // Trigger after 1 uppercase letter (`U` -> `User`) or 2 lowercase letters (`co` -> `collect`)
    const isUppercaseStart = /^[A-Z]/.test(word);
    if (!forceOpen && word.length === 0) return null;
    if (!forceOpen && !isUppercaseStart && word.length < 2) return null;

    const replaceStart = cursorOffset - word.length;
    const items = [];

    // Eloquent Models (aliased automatically by PayloadGenerator!)
    for (const m of (intro.models || [])) {
      items.push({
        label: m.short,
        insert: m.short,
        kind: 'Model',
        detail: m.table ? `${m.fqcn} (${m.table})` : m.fqcn,
        boost: 45
      });
    }

    // PHP Enums (auto-add `use` if not in global alias list)
    for (const en of (intro.enums || [])) {
      items.push({
        label: en.short,
        insert: en.short,
        autoUse: en.fqcn,
        kind: 'Enum',
        detail: en.fqcn,
        boost: 35
      });
    }

    // Project Services / Actions / Repositories (auto-add `use`!)
    for (const cl of (intro.classes || [])) {
      items.push({
        label: cl.short,
        insert: cl.short,
        autoUse: cl.fqcn,
        kind: cl.kind || 'Class',
        detail: cl.fqcn,
        boost: 25
      });
    }

    // Core Laravel Facades & Support Classes
    for (const fName of ['DB', 'Cache', 'Http', 'Schema', 'Storage', 'Str', 'Arr', 'Carbon', 'Auth', 'Hash', 'Queue', 'Artisan', 'Route', 'Log', 'Mail', 'Event']) {
      items.push({
        label: fName,
        insert: fName,
        kind: fName === 'Str' || fName === 'Arr' || fName === 'Carbon' ? 'Class' : 'Facade',
        detail: `Laravel ${fName}`,
        boost: 30
      });
    }

    // PHP Language Constructs & Keywords (`echo`, `isset`, `foreach`, `match`, etc.)
    for (const kw of PHP_CONSTRUCTS) {
      items.push(kw);
    }

    // Global Laravel & Curated PHP Helpers (prioritized with higher boost)
    const seenHelpers = new Set();
    for (const h of GLOBAL_HELPERS) {
      seenHelpers.add(h.label);
      items.push({ ...h, boost: (h.boost || 0) + 35 });
    }

    // Full Built-in PHP Functions (str_*, array_*, mb_*, json_*, date*, etc.)
    for (const fn of (builtinPhp.functions || [])) {
      if (seenHelpers.has(fn.name)) continue;
      items.push({
        label: fn.name,
        insert: `${fn.name}()`,
        cursorBack: fn.hasParams ? 1 : 0,
        kind: 'PHP',
        sig: fn.sig || '()',
        detail: 'PHP built-in'
      });
    }

    // Built-in PHP Classes (DateTime, DateTimeImmutable, PDO, Exception, etc.)
    for (const clsName of (builtinPhp.classes || [])) {
      items.push({
        label: clsName,
        insert: clsName,
        kind: 'Class',
        detail: 'PHP class'
      });
    }

    // Common Built-in PHP Constants (PHP_VERSION, PHP_EOL, JSON_PRETTY_PRINT, etc.)
    for (const cName of (builtinPhp.constants || [])) {
      items.push({
        label: cName,
        insert: cName,
        kind: 'Const',
        detail: 'PHP constant'
      });
    }

    return rankAndSlice(items, word, [replaceStart, cursorOffset]);
  }

  function extractTrailingExpression(text) {
    // Walk backwards from end of `text` to find the start of the fluent expression chain
    let depthParen = 0;
    let depthBracket = 0;
    let i = text.length - 1;

    while (i >= 0) {
      const ch = text[i];
      if (ch === ')') depthParen++;
      else if (ch === '(') {
        if (depthParen === 0) break;
        depthParen--;
      } else if (ch === ']') depthBracket++;
      else if (ch === '[') {
        if (depthBracket === 0) break;
        depthBracket--;
      } else if (depthParen === 0 && depthBracket === 0) {
        if ([';', '{', '}', '=', ',', '?', '!'].includes(ch)) {
          // Allow `?->`, `::`, and `->`
          if (ch === '?' && text[i + 1] === '-' && text[i + 2] === '>') {
            i--;
            continue;
          }
          if (ch === '>' && text[i - 1] === '-') {
            if (text[i - 2] === '?') {
              i -= 3;
            } else {
              i -= 2;
            }
            continue;
          }
          break;
        }
      }
      i--;
    }

    return text.slice(i + 1).trim();
  }

  function rankAndSlice(candidates, query, replaceRange) {
    const scored = [];
    const seen = new Set();

    for (const item of candidates) {
      const key = item.label;
      if (seen.has(key)) continue;
      const baseScore = scoreMatch(item.label, query);
      if (baseScore <= 0) continue;
      seen.add(key);
      scored.push({
        ...item,
        _score: baseScore + (item.boost || 0)
      });
    }

    scored.sort((a, b) => b._score - a._score || a.label.localeCompare(b.label));
    const top = scored.slice(0, 14);
    if (!top.length) return null;

    return {
      items: top,
      replaceRange
    };
  }

  window.BetterTinkerAutocomplete = {
    getCompletions
  };
})();
