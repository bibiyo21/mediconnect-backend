<?php

namespace Tests\Support;

/**
 * What a refund must do, written from docs/decisions/refund-state-model.md sections 2.1 to 2.4 and from nothing else. It is the expectation
 * the refund tests compare the application with, so it imports nothing from the application (RefundStateModelTest checks that). It starts at A1:
 * A0, A2 and J, where the provider is not asked, have their own tests in PaymentTest.
 *
 * A state holds what the database row says and what the provider really holds:
 *   kind, status, reason; `sent`, `way`, `handled` (bits: 0 by hand, n submission n); `number` (the newest submission) and `followed`;
 *   `late` (past the 72 hours); `window` (inside the 30 days); `books` (null, PROVIDER or HAND: how the one posting was made);
 *   `provider` (per submission: NONE never received, PENDING, SUCCEEDED, FAILED, LOST once acknowledged and now unknown).
 */
final class RefundStateModel
{
    /** D-10a (owner, 2026-12-24): a flagged refund the provider never received is submitted again under the same reference. */
    public const RESUBMIT_FLAGGED = true;

    /** States without a way out that are accepted by name. Any other one fails the test. */
    public const EXCEPTIONS = [
        'O-1' => 'The provider refused a cancellation or system refund: no action is decided yet.',
        'O-4' => 'The provider lost a refund it had acknowledged: wait, never send again.',
        'D-10a' => 'P0f, never received: only in the model without the owner answer of 2026-12-24, which shows why it was needed.',
    ];

    public const SYSTEM = 'SYSTEM';

    public const CANCELLATION = 'CANCELLATION';

    public const SET_ASIDE = 'SET_ASIDE';

    /** Section 2.2: status, the reasons it may carry, whose turn it is (how often the system asks), and the money. */
    public const ROWS = [
        'A1' => ['APPROVED', [null], 'RUN', 'owed'],
        'P0' => ['PROCESSING', [null], 'RUN', 'unknown'],
        'P0f' => ['PROCESSING', ['UNCONFIRMED', 'PROVIDER_NOT_CONFIGURED'], 'DAY', 'unknown'],
        'P1' => ['PROCESSING', [null, 'UNCONFIRMED', 'PROVIDER_NOT_CONFIGURED'], 'RUN or DAY once flagged', 'unknown'],
        'P2' => ['PROCESSING', ['RETURNED_TWICE'], 'HOUR', 'unknown'],
        'F' => ['FAILED', ['REFUSED'], 'HOUR, then DAY', 'owed'],
        'S1' => ['SUCCEEDED', [null], 'HOUR in the window, then NEVER', 'settled'],
        'S1w' => ['SUCCEEDED', ['RETURNED_TWICE'], 'HOUR', 'settled'],
        'S2' => ['SUCCEEDED', ['RETURNED_TWICE'], 'HOUR', 'settled'],
        'S2h' => ['SUCCEEDED', [null], 'HOUR in the window, then NEVER', 'settled'],
        'S2w' => ['SUCCEEDED', ['RETURNED_TWICE'], 'HOUR', 'settled'],
    ];

    /**
     * Section 2.3: where one new answer may lead. "One new answer" is about a submission whose answer is not counted yet; the entries
     * after the first are those of a refund with further submissions.
     */
    public const CELLS = [
        'A1' => ['PENDING' => ['P1'], 'SUCCEEDED' => ['S1'], 'FAILED' => ['F'], 'NEVER' => ['P1', 'S1', 'F']],
        'P0' => ['PENDING' => ['P1'], 'SUCCEEDED' => ['S1'], 'FAILED' => ['F'], 'NEVER' => ['P1', 'S1', 'F']],
        'P0f' => ['PENDING' => ['P1'], 'SUCCEEDED' => ['S1'], 'FAILED' => ['F'], 'NEVER' => ['P1', 'S1', 'F']],
        'P1' => ['PENDING' => ['P2'], 'SUCCEEDED' => ['S1', 'S1w'], 'FAILED' => ['F'], 'NEVER' => ['P1']],
        'P2' => ['PENDING' => ['P2'], 'SUCCEEDED' => ['S1w'], 'FAILED' => ['P1', 'P2'], 'NEVER' => ['P2']],
        'F' => ['PENDING' => ['P1'], 'SUCCEEDED' => ['S1'], 'FAILED' => ['F'], 'NEVER' => ['F']],
        'S1' => ['PENDING' => ['S1w'], 'SUCCEEDED' => ['S2'], 'FAILED' => ['S1'], 'NEVER' => ['S1']],
        'S1w' => ['PENDING' => ['S1w'], 'SUCCEEDED' => ['S2', 'S2w'], 'FAILED' => ['S1', 'S1w'], 'NEVER' => ['S1w']],
        'S2' => ['PENDING' => ['S2w'], 'SUCCEEDED' => ['S2'], 'FAILED' => ['S2'], 'NEVER' => ['S2']],
        'S2h' => ['PENDING' => ['S2w'], 'SUCCEEDED' => ['S2'], 'FAILED' => ['S2h'], 'NEVER' => ['S2h']],
        'S2w' => ['PENDING' => ['S2w'], 'SUCCEEDED' => ['S2', 'S2w'], 'FAILED' => ['S2', 'S2h', 'S2w'], 'NEVER' => ['S2w']],
    ];

    /** The number of submissions that fit the bit sets (G-5). */
    private const MOST_SUBMISSIONS = 30;

    public function __construct(public readonly bool $resubmitFlagged = self::RESUBMIT_FLAGGED) {}

    /** @return array<string, mixed> approved, nothing sent */
    public static function start(string $kind): array
    {
        return ['kind' => $kind, 'status' => 'APPROVED', 'reason' => null, 'sent' => 0, 'way' => 0, 'handled' => 0, 'number' => 1, 'followed' => 1,
            'late' => false, 'window' => false, 'books' => null, 'provider' => [1 => 'NONE']];
    }

    /** Section 2.2: the row this state is in. */
    public function row(array $s): string
    {
        [$sent, $way] = [self::count($s['sent']), self::count($s['way'])];

        return match (true) {
            $s['status'] === 'APPROVED' => 'A1',
            $s['status'] === 'FAILED' => 'F',
            $s['status'] === 'PROCESSING' => $way === 0 ? ($s['reason'] === null ? 'P0' : 'P0f') : ($way === 1 ? 'P1' : 'P2'),
            $sent === 1 => $way === 0 ? 'S1' : 'S1w',
            $way > 0 => 'S2w',
            default => ($s['sent'] & ~$s['handled']) === 0 ? 'S2h' : 'S2',
        };
    }

    /** @return list<string> the actions a person can ask for */
    public function actions(array $s): array
    {
        return match ($this->row($s)) {
            'F' => match (true) {
                $s['kind'] !== self::SET_ASIDE => [],
                $s['number'] < self::MOST_SUBMISSIONS => ['RESEND', 'MANUAL_RETURN'],
                default => ['MANUAL_RETURN'],
            },
            'S2' => ['HANDLED_OUTSIDE'],
            default => [],
        };
    }

    /** @return 'RUN'|'HOUR'|'DAY'|'NEVER' how soon reconciliation asks again */
    public function asks(array $s): string
    {
        return match ($this->row($s)) {
            'A1', 'P0' => 'RUN',
            'P0f' => 'DAY',
            'P1' => $s['reason'] === null ? 'RUN' : 'DAY',
            'P2', 'S1w', 'S2', 'S2w' => 'HOUR',
            'F' => $s['window'] ? 'HOUR' : 'DAY',
            default => $s['window'] ? 'HOUR' : 'NEVER',
        };
    }

    /** Returns the books do not show: every one after the first. */
    public function outsideBooks(array $s): int
    {
        return max(0, self::count($s['sent']) - 1);
    }

    /** Whether a check submits the newest number: only when it was never received and nothing else is or was held (section 4, M-2). */
    public function submits(array $s): bool
    {
        [$sent, $way] = $this->facts($s);

        return in_array($s['status'], ['APPROVED', 'PROCESSING'], true) && $sent === 0 && $way === 0
            && self::answer($s, $s['number']) === 'NEVER' && $s['followed'] === $s['number']
            && ($s['reason'] === null || $this->resubmitFlagged);
    }

    /**
     * What can happen in this state, by name:
     *   check[>X]        the system asks; a submission it makes is answered X
     *   lost>X, dropped  the submission arrived as X, or did not arrive, and we got no answer
     *   down, changed    the provider cannot be reached, or another one is configured
     *   ACTION[@down|@changed]  two people carry the action out
     *   provider:n:X     the provider moves submission n to X (`$breach`: also against the contract)
     *   deadline, window the 72 hours or the 30 days end
     *
     * @return list<string>
     */
    public function inputs(array $s, bool $breach): array
    {
        $inputs = [];
        if ($this->asks($s) !== 'NEVER') {
            $inputs = $this->submits($s)
                ? ['check>PENDING', 'check>SUCCEEDED', 'check>FAILED', 'lost>PENDING', 'lost>SUCCEEDED', 'lost>FAILED', 'dropped', 'down', 'changed']
                : ['check', 'down', 'changed'];
        }
        foreach ($this->actions($s) as $action) {
            array_push($inputs, $action, "{$action}@down", "{$action}@changed");
        }
        foreach ($s['provider'] as $n => $held) {
            foreach (self::providerMoves($held, $breach) as $to) {
                $inputs[] = "provider:{$n}:{$to}";
            }
        }
        if ($s['status'] === 'PROCESSING' && ! $s['late']) {
            $inputs[] = 'deadline';
        }
        if ($s['window'] && in_array($s['status'], ['FAILED', 'SUCCEEDED'], true)) {
            $inputs[] = 'window';
        }

        return $inputs;
    }

    /** @return list<string> a provider that keeps its contract only settles what is on its way */
    public static function providerMoves(string $held, bool $breach): array
    {
        $kept = $held === 'PENDING' ? ['SUCCEEDED', 'FAILED'] : [];
        $broken = ['FAILED' => ['PENDING', 'SUCCEEDED'], 'PENDING' => ['LOST'], 'LOST' => ['PENDING', 'SUCCEEDED', 'FAILED']][$held] ?? [];

        return $breach ? [...$kept, ...$broken] : $kept;
    }

    /** Whether this move of the provider breaks the contract. */
    public static function breaks(array $s, string $input): bool
    {
        [$what, $n, $to] = [...explode(':', $input), '', ''];

        return $what === 'provider' && ! in_array($to, self::providerMoves($s['provider'][(int) $n], false), true);
    }

    /** @return array{0: array<string, mixed>, 1: bool} the state afterwards, and whether an action was refused */
    public function step(array $s, string $input): array
    {
        if (str_starts_with($input, 'provider:')) {
            [, $n, $to] = explode(':', $input);
            $s['provider'][(int) $n] = $to;

            return [$s, false];
        }
        [$what, $how] = [...explode('>', $input), ''];
        [$action, $trouble] = [...explode('@', $input), ''];

        return match (true) {
            $input === 'deadline' => [['late' => true] + $s, false],
            $input === 'window' => [['window' => false] + $s, false],
            $what === 'check' => [$this->check($s, $how), false],
            $what === 'lost' => [$this->noAnswer(self::received($s, $how)), false],
            in_array($input, ['down', 'dropped'], true) => [$this->noAnswer($s), false],
            $input === 'changed' => [$this->anotherProvider($s), false],
            $trouble !== '' => [$s, true],
            default => $this->act($s, $action),
        };
    }

    /** Section 2.1: all answers change the facts first; then the status follows from the facts; then the reason. */
    private function check(array $s, string $taken): array
    {
        $before = $s;
        if ($submitted = $this->submits($s)) {
            $s = self::received($s, $taken);
        }
        $open = in_array($s['status'], ['APPROVED', 'PROCESSING'], true);
        if ($submitted) {
            $s = ['late' => false, 'reason' => null] + $s; // answered: a new 72 hours
        }
        [$s['sent'], $s['way']] = $this->facts($s);
        $held = ($s['sent'] & ~1) !== 0 ? $s['sent'] & ~1 : $s['way'];

        // The number followed: one that was sent, else the one followed already, else the first on its way.
        if ($held !== 0 && $before['status'] !== 'SUCCEEDED' && (($held >> $s['followed']) & 1) === 0) {
            $s = ['followed' => self::first($held), 'late' => false] + $s;
        }
        if ($before['status'] === 'FAILED' && $held !== 0) {
            $s = ['late' => false, 'reason' => null] + $s;
        }
        $s['status'] = match (true) {
            $s['sent'] !== 0 => 'SUCCEEDED',
            $s['way'] !== 0 => 'PROCESSING',
            self::answer($s, $s['followed']) === 'FAILED', ! $open => 'FAILED',
            default => 'PROCESSING',
        };
        if ($s['status'] === 'SUCCEEDED' && $s['books'] === null) {
            $s = ['books' => 'PROVIDER', 'window' => $s['number'] > 1] + $s;
        } elseif ($s['status'] === 'FAILED' && $before['status'] !== 'FAILED') {
            $s['window'] = true;
        }

        return self::tidy(['reason' => $this->reason($s)] + $s);
    }

    /** Forgets what no longer matters: the 72 hours of a refund that is not open, the 30 days of one that is. */
    private static function tidy(array $s): array
    {
        return ['late' => $s['status'] === 'PROCESSING' && $s['late'], 'window' => in_array($s['status'], ['FAILED', 'SUCCEEDED'], true) && $s['window']] + $s;
    }

    /** Why it is on the list for a person, once the facts and the status are known. */
    private function reason(array $s): ?string
    {
        $all = $s['sent'] | $s['way'];
        $answered = self::answer($s, $s['followed']) !== 'NEVER' || $s['way'] !== 0;
        $kept = match (true) {
            $s['reason'] === 'RETURNED_TWICE' => null,
            $s['reason'] === 'PROVIDER_NOT_CONFIGURED' && ($answered || $this->resubmitFlagged) => null,
            default => $s['reason'],
        };

        return match (true) {
            $s['status'] === 'FAILED' => 'REFUSED',
            self::count($all) > 1 && ($all & ~$s['handled']) !== 0 => 'RETURNED_TWICE',
            $s['status'] === 'SUCCEEDED' => null,
            default => $kept ?? ($s['late'] ? 'UNCONFIRMED' : null),
        };
    }

    /** An exception is never an answer: no fact changes. Past the 72 hours an open refund is flagged. */
    private function noAnswer(array $s): array
    {
        if (in_array($s['status'], ['FAILED', 'SUCCEEDED'], true)) {
            return $s;
        }

        return ['status' => 'PROCESSING', 'reason' => $s['reason'] ?? ($s['late'] ? 'UNCONFIRMED' : null)] + $s;
    }

    private function anotherProvider(array $s): array
    {
        return in_array($s['status'], ['FAILED', 'SUCCEEDED'], true) ? $s : ['status' => 'PROCESSING', 'reason' => $s['reason'] ?? 'PROVIDER_NOT_CONFIGURED'] + $s;
    }

    /** @return array{0: array<string, mixed>, 1: bool} the provider is asked first, and what it says applies first */
    private function act(array $s, string $action): array
    {
        $s = $this->check($s, '');
        if (! in_array($action, $this->actions($s), true)) {
            return [$s, true];
        }
        $next = $s['number'] + 1;

        return [self::tidy(match ($action) {
            'RESEND' => ['status' => 'APPROVED', 'reason' => null, 'number' => $next, 'followed' => $next, 'late' => false, 'provider' => $s['provider'] + [$next => 'NONE']] + $s,
            'MANUAL_RETURN' => ['status' => 'SUCCEEDED', 'reason' => null, 'sent' => $s['sent'] | 1, 'books' => 'HAND', 'window' => true] + $s,
            'HANDLED_OUTSIDE' => ['reason' => null, 'handled' => $s['sent'], 'window' => true] + $s,
        }), false];
    }

    /**
     * Every state that can be reached, by the shortest path.
     *
     * @param  int  $most  how many submissions are followed; the action that would add one more is not taken
     * @param  int  $breaches  how often the provider may break its contract on one path; -1 is without limit
     * @return array<string, array{state: array<string, mixed>, left: int, from: string|null, by: string|null, moves: array<string, string>}>
     *                                                                                                                                        by key; `moves` gives the key each input leads to
     */
    public function explore(array $start, int $most, int $breaches): array
    {
        $key = fn (array $s, int $left): string => $left.'|'.implode('|', array_map(fn ($v) => is_array($v) ? implode(',', $v) : var_export($v, true), $s));
        ksort($start);
        $first = $key($start, $breaches);
        $nodes = [$first => ['state' => $start, 'left' => $breaches, 'from' => null, 'by' => null, 'moves' => []]];
        for ($queue = [$first]; $queue !== []; $queue = $later) {
            $later = [];
            foreach ($queue as $at) {
                ['state' => $s, 'left' => $left] = $nodes[$at];
                foreach ($this->inputs($s, $left !== 0) as $input) {
                    if ($input === 'RESEND' && $s['number'] >= $most) {
                        continue;
                    }
                    [$next] = $this->step($s, $input);
                    ksort($next);
                    $over = $left > 0 && self::breaks($s, $input) ? $left - 1 : $left;
                    $to = $key($next, $over);
                    $nodes[$at]['moves'][$input] = $to;
                    if (! isset($nodes[$to])) {
                        $nodes[$to] = ['state' => $next, 'left' => $over, 'from' => $at, 'by' => $input, 'moves' => []];
                        $later[] = $to;
                    }
                }
            }
        }

        return $nodes;
    }

    /**
     * The steps to try on a real database: each different combination of state, answers and input once, on the shortest path to it.
     *
     * @return array<string, array<string, mixed>> the nodes of explore() that must be visited, each with `try` (inputs) and `next` (keys by input)
     */
    public function plan(array $start, int $most, int $breaches): array
    {
        $nodes = $this->explore($start, $most, $breaches);
        $done = $visit = [];
        foreach ($nodes as $at => $node) {
            $s = $node['state'];
            foreach ($node['moves'] as $input => $to) {
                if (preg_match('/^(provider:|deadline|window)/', $input) === 1) {
                    continue; // nothing of ours runs
                }
                $kind = json_encode([$this->row($s), $s['reason'], self::count($s['sent']), self::count($s['way']), $s['handled'] !== 0, $s['provider'], $s['late'], $s['window'], $s['followed'] === $s['number'], $input]);
                if (isset($done[$kind])) {
                    continue;
                }
                $done[$kind] = true;
                $visit[$at]['try'][] = $input;
                for ($child = $at; ($from = $nodes[$child]['from']) !== null && ! isset($visit[$from]['next'][$nodes[$child]['by']]); $child = $from) {
                    $visit[$from]['next'][$nodes[$child]['by']] = $child;
                }
            }
        }

        foreach ($visit as $at => $v) {
            $visit[$at] = ['state' => $nodes[$at]['state'], 'try' => $v['try'] ?? [], 'next' => $v['next'] ?? []];
        }

        return $visit;
    }

    /** @return array{0: int, 1: int} what is sent and what is on its way, once the provider's present answers are counted */
    public function facts(array $s): array
    {
        [$sent, $way] = [$s['sent'], $s['way']];
        foreach (array_keys($s['provider']) as $n) {
            match (self::answer($s, $n)) {
                'SUCCEEDED' => $sent |= 1 << $n,
                'PENDING' => $way |= 1 << $n,
                'FAILED' => $way &= ~(1 << $n),
                'NEVER' => null, // takes nothing off
            };
        }

        return [$sent, $way & ~$sent];
    }

    /** @return array<int, string> the answers that are not counted yet, by submission */
    public function news(array $s): array
    {
        $news = [];
        foreach (array_keys($s['provider']) as $n) {
            $answer = self::answer($s, $n);
            $known = match ($answer) {
                'SUCCEEDED' => (($s['sent'] >> $n) & 1) === 1,
                'PENDING' => ((($s['sent'] | $s['way']) >> $n) & 1) === 1,
                'FAILED' => (($s['way'] >> $n) & 1) === 0 && ! ($s['status'] !== 'FAILED' && $s['followed'] === $n && $s['books'] === null && $s['way'] === 0),
                default => ! (($s['way'] >> $n) & 1) && ! ($s['way'] === 0 && $s['followed'] === $n && $s['number'] === $n && $s['books'] === null),
            };
            if (! $known) {
                $news[$n] = $answer;
            }
        }

        return $news;
    }

    /** Why this state may stay without a way out, or null when it must have one. */
    public function exception(array $s): ?string
    {
        return match (true) {
            // Refused, whether the next check has already found out or not.
            $s['kind'] !== self::SET_ASIDE && array_unique($s['provider']) === [1 => 'FAILED'] => 'O-1',
            in_array('LOST', $s['provider'], true) => 'O-4',
            $this->row($s) === 'P0f' && ! $this->resubmitFlagged && self::answer($s, $s['number']) === 'NEVER' => 'D-10a',
            default => null,
        };
    }

    /**
     * Section 2.4: an entry of amount 0. The state: `named` (what the provider names now), `closed`, `handled` (the amount handled outside),
     * `askedNamed` (what it named when that was handled), `differs` (row Z6) and `booked`.
     *
     * @return array{0: string, 1: string, 2: string|null, 3: list<string>, 4: string|null} row, status, reason, actions, outside the books
     */
    public static function entry(array $e): array
    {
        return match (true) {
            $e['booked'] => ['Z7', 'REQUESTED', null, [], null],
            $e['handled'] !== null => $e['differs'] ? ['Z6', 'CLOSED', 'REPORTED_AFTER_HANDLED', ['HANDLED_OUTSIDE'], $e['handled']] : ['Z5', 'CLOSED', null, [], $e['handled']],
            $e['closed'] => $e['named'] === null ? ['Z3', 'CLOSED', null, [], null] : ['Z4', 'CLOSED', 'REPORTED_AFTER_CLOSE', ['HANDLED_OUTSIDE'], $e['named']],
            default => $e['named'] === null ? ['Z1', 'REQUESTED', null, ['CLOSE'], null] : ['Z2', 'REQUESTED', null, ['HANDLED_OUTSIDE'], $e['named']],
        };
    }

    public static function entryStart(): array
    {
        return ['named' => null, 'closed' => false, 'handled' => null, 'askedNamed' => null, 'differs' => false, 'booked' => false];
    }

    /** The provider names `$named` ("500", or "500 PHP" when it is usable), or nothing (null). */
    public static function entryNames(array $e, ?string $named): array
    {
        $usable = $named !== null && str_contains($named, ' ');
        if ($e['handled'] === null) {
            return ['named' => $named, 'booked' => $usable] + $e;
        }
        $differs = match (true) {
            $named === $e['handled'] => false,
            $named === null && ! $e['differs'] => $e['askedNamed'] !== null,
            default => true,
        };

        return ['named' => $named, 'differs' => $differs] + $e;
    }

    public static function entryAct(array $e, string $action): array
    {
        return $action === 'CLOSE' ? ['closed' => true] + $e
            : ['closed' => true, 'handled' => $e['named'] ?? $e['handled'], 'askedNamed' => $e['named'], 'differs' => false] + $e;
    }

    private static function answer(array $s, int $n): string
    {
        return ['NONE' => 'NEVER', 'LOST' => 'NEVER'][$s['provider'][$n]] ?? $s['provider'][$n];
    }

    /** The newest submission reached the provider. */
    private static function received(array $s, string $as): array
    {
        $s['provider'][$s['number']] = $as;

        return $s;
    }

    private static function count(int $bits): int
    {
        return substr_count(decbin($bits), '1');
    }

    private static function first(int $bits): int
    {
        for ($n = 1; (($bits >> $n) & 1) === 0; $n++);

        return $n;
    }
}
