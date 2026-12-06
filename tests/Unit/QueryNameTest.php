<?php

use Pepeloper\Owl\Recorders\QueryRecorder;

it('describes queries', function (string $sql, array $expected) {
    expect(QueryRecorder::describe($sql))->toBe($expected);
})->with([
    ['select * from "users" where "id" = ? limit 1', ['SELECT', 'users']],
    ['select count(*) as aggregate from `orders`', ['SELECT', 'orders']],
    ['insert into `jobs` (`queue`) values (?)', ['INSERT', 'jobs']],
    ['update "users" set "name" = ?', ['UPDATE', 'users']],
    ['delete from [sessions] where [id] = ?', ['DELETE', 'sessions']],
    ['select * from `app`.`users`', ['SELECT', 'app.users']],
    ['select * from (select 1) as t', ['SELECT', null]],
    ['  SELECT 1', ['SELECT', null]],
    ['PRAGMA foreign_keys = ON', ['PRAGMA', null]],
    ['(select 1) union (select 2)', [null, null]],
]);
