<?php

use Tests\Support\RefundStateModel;

/*
 * The refund state model on its own (docs/decisions/refund-state-model.md section 5, layer 1): every state and every input, with up to three
 * submissions and a provider that keeps its contract or not. No database and no application code; PaymentTest compares the application with
 * the same model, step by step.
 */

/** @return list<string> the states of `$nodes` from which nobody can settle the refund with a provider that keeps its contract */
function no_way_out(RefundStateModel $model, array $nodes): array
{
    $into = [];
    $open = [];
    foreach ($nodes as $key => $node) {
        if ($node['state']['status'] === 'SUCCEEDED' && $node['state']['reason'] === null) {
            $open[] = $key;
        }
        foreach ($node['moves'] as $input => $to) {
            $trouble = RefundStateModel::breaks($node['state'], $input) || preg_match('/^(lost|dropped|down|changed|deadline|window)|@/', $input) === 1;
            if (! $trouble) {
                $into[$to][] = $key;
            }
        }
    }
    $reached = array_fill_keys($open, true);
    while ($open !== []) {
        foreach ($into[array_pop($open)] ?? [] as $from) {
            if (! isset($reached[$from])) {
                $reached[$from] = true;
                $open[] = $from;
            }
        }
    }

    return array_values(array_diff(array_keys($nodes), array_keys($reached)));
}

it('leaves nobody\'s money behind in any state of the model', function (string $kind, int $breaches, bool $resubmit, array $exceptions) {
    $model = new RefundStateModel($resubmit);
    $nodes = $model->explore(RefundStateModel::start($kind), 3, $breaches);
    $wrong = [];
    $steps = 0;
    $cells = [];
    foreach ($nodes as $node) {
        $s = $node['state'];
        $row = $model->row($s);
        [$status, $reasons] = RefundStateModel::ROWS[$row];
        $say = fn (string $rule) => $wrong[$rule] ??= json_encode($s);
        if ($s['status'] !== $status || ! in_array($s['reason'], $reasons, true)) {
            $say('section 2.2: status and reason of the row');
        }
        if ($model->actions($s) === [] && $model->asks($s) === 'NEVER' && ($status !== 'SUCCEEDED' || $row === 'S2')) {
            $say('rule 1: an action or a check');
        }
        if ($status === 'FAILED' && ($s['sent'] | $s['way']) !== 0) {
            $say('rule 3: FAILED holds nothing');
        }
        if (($status === 'SUCCEEDED') !== ($s['books'] !== null)) {
            $say('rule 4: one posting when it is settled');
        }
        if ($breaches === 0 && $model->outsideBooks($s) > 0) {
            $say('an honest provider never pays twice');
        }
        foreach ($node['moves'] as $input => $to) {
            $steps++;
            $next = $nodes[$to]['state'];
            if (($s['sent'] & ~$next['sent']) !== 0) {
                $say('rule 6: a sent return stays counted');
            }
            foreach ($s['provider'] as $n => $held) {
                if ((($s['way'] & ~$next['way'] & ~$next['sent']) >> $n & 1) === 1 && $held !== 'FAILED') {
                    $say('rule 6: on its way until sent or refused');
                }
                if (! str_starts_with($input, 'provider:') && $next['provider'][$n] !== $held
                    && ($s['sent'] !== 0 || $s['way'] !== 0 || $n !== $s['number'] || ! in_array($held, ['NONE', 'LOST'], true) || ! in_array($s['status'], ['APPROVED', 'PROCESSING'], true))) {
                    $say('rule 5: only the newest, and only when nothing is held');
                }
            }
            if ($s['books'] !== null && $next['books'] !== $s['books']) {
                $say('rule 4: posted once');
            }
            if (preg_match('/^(down|dropped|lost|changed)|@/', $input) === 1 && [$next['sent'], $next['way'], $next['books']] !== [$s['sent'], $s['way'], $s['books']]) {
                $say('rule 7: an exception changes no fact');
            }
            $news = array_values($model->news($s));
            if (str_starts_with($input, 'check')) {
                $cell = $news === [] ? [$row] : (count($news) === 1 ? RefundStateModel::CELLS[$row][$news[0]] : null);
                if ($cell !== null && $news === ['NEVER'] && $row === 'P0f' && ! $resubmit) {
                    $cell = ['P0f']; // D-10a
                }
                if ($cell !== null && ! in_array($model->row($next), $cell, true)) {
                    $say("section 2.3: {$row} answered ".implode($news).' became '.$model->row($next));
                }
                foreach ($news as $answer) {
                    $cells["{$row} {$answer}"] = true;
                }
                if ($next['reason'] === 'PROVIDER_NOT_CONFIGURED' && $model->exception($next) !== 'D-10a') {
                    $say('rule 10: the flag is true');
                }
            }
        }
    }
    $stuck = array_unique(array_map(fn (string $key) => $model->exception($nodes[$key]['state']) ?? 'unnamed: '.json_encode($nodes[$key]['state']), no_way_out($model, $nodes)));
    sort($stuck);

    expect($wrong)->toBe([])->and($stuck)->toBe($exceptions)
        ->and(array_diff($stuck, array_keys(RefundStateModel::EXCEPTIONS)))->toBe([]);
    if (getenv('REFUND_MODEL_COUNTS')) {
        fwrite(STDERR, sprintf("\n%s breaches=%d resubmit=%s: %d states, %d steps, cells reached: %d", $kind, $breaches, var_export($resubmit, true), count($nodes), $steps, count($cells)));
    }
})->with([
    'system' => [RefundStateModel::SYSTEM, 0, false, ['D-10a']],
    'system, contract broken' => [RefundStateModel::SYSTEM, -1, false, ['D-10a', 'O-4']],
    'cancellation' => [RefundStateModel::CANCELLATION, 0, false, ['D-10a']],
    'set aside' => [RefundStateModel::SET_ASIDE, 0, false, ['D-10a']],
    'set aside, contract broken' => [RefundStateModel::SET_ASIDE, -1, false, ['D-10a', 'O-4']],
    'system, once D-10a is answered yes' => [RefundStateModel::SYSTEM, 0, true, []],
    'system, contract broken, once D-10a is answered yes' => [RefundStateModel::SYSTEM, -1, true, ['O-4']],
    'cancellation, once D-10a is answered yes' => [RefundStateModel::CANCELLATION, 0, true, []],
    'set aside, once D-10a is answered yes' => [RefundStateModel::SET_ASIDE, 0, true, []],
    'set aside, contract broken, once D-10a is answered yes' => [RefundStateModel::SET_ASIDE, -1, true, ['O-4']],
]);

it('reaches every row and every cell of the tables', function () {
    $model = new RefundStateModel(true);
    $seen = [];
    foreach ($model->explore(RefundStateModel::start(RefundStateModel::SET_ASIDE), 3, 2) as $node) {
        $row = $model->row($node['state']);
        $seen[$row] ??= [];
        foreach ($model->news($node['state']) as $answer) {
            $seen[$row][$answer] = true;
        }
    }
    $unreached = [];
    foreach (RefundStateModel::CELLS as $row => $answers) {
        foreach ($answers as $answer => $rows) {
            // An answer that is known already is never new: in those cells nothing changes.
            if (! isset($seen[$row][$answer]) && $rows !== [$row]) {
                $unreached[] = "{$row} {$answer}";
            }
        }
    }

    expect(array_diff(array_keys(RefundStateModel::ROWS), array_keys($seen)))->toBe([])->and($unreached)->toBe(['A1 FAILED']); // nothing was submitted yet
});

it('imports nothing from the application', function () {
    $code = (string) file_get_contents(dirname(__DIR__, 2).'/Support/RefundStateModel.php');
    $names = array_filter(PhpToken::tokenize($code), fn (PhpToken $t) => $t->is([T_USE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]));

    expect(array_values(array_map(fn (PhpToken $t) => $t->text, $names)))->toBe(['Tests\Support']);
});
