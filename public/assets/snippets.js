window.BETTER_TINKER_RECIPES = [
  {
    id: 'recipe-eloquent-latest',
    title: 'Latest Eloquent Records',
    category: 'Eloquent',
    code: `<?php

$users = User::query()
    ->latest()
    ->limit(5)
    ->get(); //?

$users->toArray();`
  },
  {
    id: 'recipe-safe-write',
    title: 'Safe Write Test (Use with Rollback)',
    category: 'Database',
    code: `<?php

$before = DB::table('users')->count(); //?

// Toggle Rollback in the header to revert mutations automatically
$after = DB::table('users')->count(); //?

['before' => $before, 'after' => $after];`
  },
  {
    id: 'recipe-raw-sql',
    title: 'Inspect Interpolated SQL',
    category: 'Database',
    code: `<?php

$query = DB::table('users')
    ->where('created_at', '>=', now()->subDays(7))
    ->orderByDesc('id');

method_exists($query, 'toRawSql') ? $query->toRawSql() : $query->toSql();`
  },
  {
    id: 'recipe-collection',
    title: 'Collection Pipeline',
    category: 'Collections',
    code: `<?php

$orders = collect([
    ['id' => 101, 'status' => 'paid', 'amount' => 450],
    ['id' => 102, 'status' => 'pending', 'amount' => 180],
    ['id' => 103, 'status' => 'paid', 'amount' => 920],
]);

$total = $orders->where('status', 'paid')->sum('amount'); //?

$orders->where('status', 'paid')->values();`
  },
  {
    id: 'recipe-app-overview',
    title: 'Application & Environment Info',
    category: 'System',
    code: `<?php

[
    'app' => function_exists('config') ? config('app.name') : 'Plain PHP',
    'env' => function_exists('app') ? app()->environment() : 'cli',
    'php' => PHP_VERSION,
    'db' => function_exists('config') ? config('database.default') : null,
    'cache' => function_exists('config') ? config('cache.default') : null,
];`
  }
];
