<?php

declare(strict_types=1);

require_once __DIR__ . '/FluentQueryBuilder.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE, role TEXT, active INTEGER, points INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, total REAL)');

$qb = FluentQueryBuilder::using($pdo)->setDialect('sqlite');

$qb->newQuery()->from('users')->insert(['email' => 'a@x.test', 'role' => 'admin', 'active' => 1, 'points' => 10]);
$qb->newQuery()->from('users')->insert(['email' => 'b@x.test', 'role' => 'user', 'active' => 1, 'points' => 20]);
$qb->newQuery()->from('users')->insert(['email' => 'c@x.test', 'role' => 'guest', 'active' => 0, 'points' => 5]);

$upsert = $qb->newQuery()->from('users')->upsert(
    ['email' => 'b@x.test', 'role' => 'manager', 'active' => 1, 'points' => 30],
    'email',
    ['role', 'points']
);

$pdo->exec('INSERT INTO orders(user_id, total) VALUES (1, 100.50), (1, 30.00), (2, 50.00)');

$list = $qb->newQuery()->from('users u')
    ->select('u.id', 'u.email')
    ->where('u.active', 1)
    ->whereExists(function (FluentQueryBuilder $sq): void {
        $sq->from('orders o')->select('1')->whereColumn('o.user_id', 'u.id');
    })
    ->orderBy('u.id', 'ASC')
    ->get();

$sub = FluentQueryBuilder::query()
    ->from('orders')
    ->select('user_id', 'SUM(total) AS amount')
    ->groupBy('user_id');

$joined = $qb->newQuery()->from('users u')
    ->select('u.email', 's.amount')
    ->joinSub($sub, 's', 's.user_id', '=', 'u.id')
    ->whereLike('u.email', '%@x.test')
    ->orderBy('u.id', 'ASC')
    ->get();

$page = $qb->newQuery()->from('users')->select('id')->orderBy('id')->paginate(1, 2);

$sum = $qb->newQuery()->from('users')->sum('points');
$countDistinct = $qb->newQuery()->from('users')->countDistinct('role');

$qb->transaction(function (FluentQueryBuilder $tx): void {
    $tx->from('users')->where('email', 'a@x.test')->update(['points' => 99]);
});

$deleted = $qb->newQuery()->from('users')->where('active', 0)->delete();

$result = [
    'upsert' => $upsert,
    'list_count' => count($list),
    'joined_count' => count($joined),
    'page_total' => $page['total'],
    'sum_points' => $sum,
    'count_distinct_role' => $countDistinct,
    'deleted' => $deleted,
];

echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
