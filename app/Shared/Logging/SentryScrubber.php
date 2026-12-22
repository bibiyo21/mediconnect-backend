<?php

namespace App\Shared\Logging;

use Illuminate\Database\QueryException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Stacktrace;

/**
 * before_send / before_breadcrumb for Sentry (config/sentry.php).
 *
 * Error reports leave the platform, so they get the strictest treatment:
 * request bodies, cookies and stack-frame variables are always dropped (they may
 * hold clinical or HMO data), query strings are dropped except a few numeric
 * paging parameters, everything else that carries text (headers, extra, tags,
 * contexts, spans, transaction names, messages, breadcrumbs) goes through the
 * same redaction as the logs, and no personal data is attached
 * (send_default_pii stays false).
 */
final class SentryScrubber
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        // The application sets no user; one set by a library or a later change does not leave either.
        $event->setUser(null);

        $request = $event->getRequest();

        if ($request !== []) {
            unset($request['data'], $request['cookies']);

            $queryString = $request['query_string'] ?? null;
            unset($request['query_string']);
            $request = self::clean($request);
            if (is_string($queryString) && ($safe = RedactSensitiveData::safeQueryString($queryString)) !== '') {
                $request['query_string'] = $safe;
            }

            $event->setRequest($request);
        }

        $event->setExtra(self::clean($event->getExtra()));
        /** @var array<string, string> $tags */
        $tags = self::clean($event->getTags());
        $event->setTags($tags);

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, self::clean($context));
        }

        if ($event->getTransaction() !== null) {
            $event->setTransaction(RedactSensitiveData::scrubMessage($event->getTransaction()));
        }

        if ($event->getMessage() !== null) {
            $formatted = $event->getMessageFormatted();
            $event->setMessage(
                RedactSensitiveData::scrubMessage($event->getMessage()),
                array_values(self::clean($event->getMessageParams())),
                $formatted === null ? null : RedactSensitiveData::scrubMessage($formatted),
            );
        }

        $event->setBreadcrumb(array_map(self::beforeBreadcrumb(...), $event->getBreadcrumbs()));

        // Function arguments must never leave, whatever zend.exception_ignore_args says on this machine.
        self::dropFrameVariables($event->getStacktrace());

        // A query error is reported as SQLSTATE plus the statement with placeholders: never the bindings.
        $query = $hint?->exception instanceof QueryException ? $hint->exception : null;
        foreach ($event->getExceptions() as $exception) {
            $value = $query !== null && $exception->getType() === $query::class
                ? RedactSensitiveData::scrubQueryMessage($exception->getValue(), $query->getSql())
                : $exception->getValue();
            $exception->setValue(RedactSensitiveData::scrubMessage($value));
            self::dropFrameVariables($exception->getStacktrace());
        }

        return $event;
    }

    /**
     * Performance transactions bypass before_send, so they get their own pass:
     * the same handling, plus span descriptions (SQL, URLs), data and tags.
     */
    public static function beforeSendTransaction(Event $event, ?EventHint $hint = null): Event
    {
        $event = self::beforeSend($event, $hint);

        foreach ($event->getSpans() as $span) {
            if ($span->getDescription() !== null) {
                $span->setDescription(RedactSensitiveData::scrubMessage($span->getDescription()));
            }

            // Span::setData merges by key, and clean() keeps every key.
            $span->setData(self::clean($span->getData()));
            /** @var array<string, string> $tags */
            $tags = self::clean($span->getTags());
            $span->setTags($tags);
        }

        return $event;
    }

    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        if ($breadcrumb->getMessage() !== null) {
            $breadcrumb = $breadcrumb->withMessage(RedactSensitiveData::scrubMessage($breadcrumb->getMessage()));
        }

        foreach (self::clean($breadcrumb->getMetadata()) as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, $value);
        }

        return $breadcrumb;
    }

    /**
     * Redaction by key and by text. Objects (an exception in a log context, a model) become their
     * class name: the SDK would otherwise serialize what is inside them.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function clean(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_object($value)) {
                $value = $value::class;
            }
        });

        return RedactSensitiveData::scrubArray($data);
    }

    private static function dropFrameVariables(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }
}
