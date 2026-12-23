<?php

/*
 * Queries live in app/Repositories. The files that predate the rule are listed,
 * with their count, in data-access-pending.php; T-186 to T-189 empty that list.
 *
 * The count is exact on purpose. A query added to a listed file fails, and so
 * does one removed without lowering its line: otherwise the slack would let the
 * next one in unseen. What it cannot see is one query swapped for another.
 */
it('has no query outside a repository beyond the ones still to migrate', function () {
    $actual = dataAccessOutsideRepositories();
    $pending = require __DIR__.'/data-access-pending.php';

    $lines = [];
    foreach (array_unique([...array_keys($actual), ...array_keys($pending)]) as $file) {
        [$now, $listed] = [$actual[$file] ?? 0, $pending[$file] ?? 0];
        if ($now > $listed) {
            $lines[] = "{$file}: {$now} queries, {$listed} listed. Move the new one to a repository in app/Repositories.";
        } elseif ($now < $listed) {
            $lines[] = $now === 0
                ? "{$file}: clean now. Delete its line from data-access-pending.php."
                : "{$file}: fewer queries. Its line is now: '{$file}' => {$now},";
        }
    }

    expect(implode("\n", $lines))->toBe('');
});

it('finds the usual ways to write a query', function (string $code) {
    expect(dataAccessIn("use App\\Models\\User;\nuse App\\Models\\Share as Clip;\n".$code))->toHaveCount(1);
})->with([
    'query()' => 'User::query()->find(1);',
    'a static verb' => 'User::where("id", 1)->first();',
    'trashed rows' => 'User::onlyTrashed()->get();',
    'an aliased model' => 'Clip::with("user")->get();',
    'a full class name' => '\App\Models\Place::find(1);',
    'a class in a variable' => '$model::query()->delete();',
    'the DB facade' => 'DB::table("users")->get();',
    'a new query from a model' => '$user->newQuery()->first();',
    'a relation' => '$user->follows()->where("id", 1);',
    'a relation, null-safe and across lines' => "\$request->user()\n    ?->follows()\n    ?->with('followee');",
    'a relation, through a scope' => '$place->reviews()->visible();',
    'a relation, kept for later' => '$query = $user->follows();',
    'a relation, passed along' => 'KeysetPage::query($user->follows(), 25);',
    'the owner of a record' => '$group->user()->exists();',
    'the owner, further along' => '$this->share->user()->first();',
    'the owner, inside a model' => 'namespace App\Models\Concerns; $this->user()->first();',
    'a namespace import' => 'use App\Models; Models\Place::query();',
    'a new model' => '(new User)->where("id", 1);',
    'a class a call returns' => 'static::getModel()::query();',
    'a class in a property' => '$this->model::latest();',
    'a relation of the model a resource wraps' => 'namespace App\Http\Resources; $this->tags();',
    'a relation from a trait' => '$user->tokens()->delete();',
]);

it('leaves alone what is not a query', function (string $code) {
    expect(dataAccessIn("use App\\Models\\Place;\nuse App\\Models\\User;\n".$code))->toBe([]);
})->with([
    'the signed-in user' => '$request->user()->id; $request->user()->can("view", $place); $request->user()->update([]); $this->user()?->can("x");',
    'a method a form request declares' => 'namespace App\Http\Requests\Offers; $place = $this->place();',
    'a method of the request' => '$place = $request->place();',
    'the items of a page' => '$paginator->items();',
    'setting a belongs-to' => '$run->share()->associate($share);',
    'switching events or search off' => 'User::withoutEvents(fn () => null); User::withoutSyncingToSearch(fn () => null);',
    'a table name' => '(new User)->getTable();',
    'a collection' => '$users->where("id", 1)->first();',
    'a class name' => 'User::class;',
    'a helper the model declares' => 'Place::normalizeName("x");',
    'a comment' => '/* User::query() */ // DB::table("users")',
    'a transaction' => 'DB::transaction(fn () => null);',
    'a class of the same name from elsewhere' => 'OtherUser::find(1); Other\User::find(1);',
]);
