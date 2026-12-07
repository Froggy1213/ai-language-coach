<?php

namespace App\Observability;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;

/**
 * Redacts learner speech transcripts, practice prompts, and corrections from
 * Sentry events and breadcrumbs before they leave the process (plan §5, §7).
 *
 * Mirrors the privacy scrubber in `agent/sentry_integration.py`: we ship the
 * shape of a failure and its session/timing tags, never the learner's words.
 */
final class SentryEventScrubber
{
    public const string REDACTED = '[REDACTED]';

    /**
     * Normalized (lowercase, underscores) keys that may carry learner speech,
     * prompts, or credentials.
     *
     * @var list<string>
     */
    private const array SENSITIVE_KEYS = [
        'transcript',
        'dialogue',
        'practice_prompt',
        'practiceprompt',
        'user_utterance',
        'userutterance',
        'correction',
        'explanation',
        'last_user_transcript',
        'text_content',
        'raw_text_content',
        'user_speech',
        'learner_speech',
        'user_transcript',
        'usertranscript',
        'learner_transcript',
        'user_input',
        'learner_utterance',
        'utterance',
        'password',
        'password_confirmation',
        'current_password',
        'currentpassword',
        'new_password',
        'newpassword',
        'token',
        'signature',
        'livekit_token',
        'livekittoken',
        'user_prompt',
        'userprompt',
        'authorization',
        'cookie',
        'set_cookie',
        'x_internal_secret',
        'x_xsrf_token',
        'x_csrf_token',
        'stripe_signature',
        'stripe_secret',
        'api_key',
        'access_token',
        'client_secret',
    ];

    public static function scrubEvent(Event $event, ?EventHint $hint = null): ?Event
    {
        $extra = $event->getExtra();
        if ($extra !== []) {
            /** @var array<string, mixed> $scrubbedExtra */
            $scrubbedExtra = self::scrubValue($extra);
            $event->setExtra($scrubbedExtra);
        }

        foreach ($event->getContexts() as $name => $contextData) {
            if (is_array($contextData) && $contextData !== []) {
                /** @var array<string, mixed> $scrubbedContext */
                $scrubbedContext = self::scrubValue($contextData);
                $event->setContext($name, $scrubbedContext);
            }
        }

        $request = $event->getRequest();
        if ($request !== []) {
            /** @var array<string, mixed> $scrubbedRequest */
            $scrubbedRequest = self::scrubValue($request);
            $event->setRequest($scrubbedRequest);
        }

        $tags = $event->getTags();
        if ($tags !== []) {
            $scrubbedTags = [];
            foreach ($tags as $tagKey => $tagValue) {
                $scrubbedTags[$tagKey] = self::isSensitiveKey((string) $tagKey)
                    ? self::REDACTED
                    : self::scrubText((string) $tagValue);
            }
            $event->setTags($scrubbedTags);
        }

        $user = $event->getUser();
        if ($user instanceof UserDataBag) {
            $user->setEmail(null);
            $user->setIpAddress(null);
            $user->setUsername(null);

            foreach ($user->getMetadata() as $key => $value) {
                $scrubbed = self::isSensitiveKey((string) $key)
                    ? self::REDACTED
                    : self::scrubValue($value);
                $user->setMetadata((string) $key, $scrubbed);
            }

            $event->setUser($user);
        }

        $breadcrumbs = $event->getBreadcrumbs();
        if ($breadcrumbs !== []) {
            $scrubbedBreadcrumbs = [];
            foreach ($breadcrumbs as $breadcrumb) {
                $scrubbed = self::scrubBreadcrumb($breadcrumb);
                if ($scrubbed instanceof Breadcrumb) {
                    $scrubbedBreadcrumbs[] = $scrubbed;
                }
            }
            $event->setBreadcrumb($scrubbedBreadcrumbs);
        }

        // Exception messages are formatted by the application, not the SDK, and
        // a previous version put the model payload (including user_utterance)
        // straight into the message. Scrub the message and every exception value
        // as well, so a future caller cannot reintroduce the same leak.
        $message = $event->getMessage();
        if (is_string($message) && $message !== '') {
            $event->setMessage(self::scrubText($message));
        }

        $exceptions = $event->getExceptions();
        if ($exceptions !== []) {
            foreach ($exceptions as $exception) {
                $exception->setValue(self::scrubText($exception->getValue()));
            }

            $event->setExceptions($exceptions);
        }

        return $event;
    }

    /**
     * Redacts values that appear as JSON fields inside free-form text.
     *
     * Exception messages are the one place a payload can reach Sentry without
     * passing through `scrubValue()`: the thrower formats a string, so the key
     * and its value are embedded in prose. The pattern handles the JSON-shaped
     * message this application produced (`... response: {"mistakes":[{"user_utterance":"..."}]}`)
     * while leaving ordinary diagnostics intact.
     */
    public static function scrubText(string $text): string
    {
        $keys = implode('|', array_map(
            static fn (string $key): string => str_replace('_', '[_-]', preg_quote($key, '/')),
            self::SENSITIVE_KEYS,
        ));

        $pattern = '/(?i)("(?:'.$keys.')"\s*:\s*)(?<val>'
            .'"(?:\\\\.|[^"\\\\])*"'
            .'|\[(?:\s*(?&val)(?:\s*,\s*(?&val))*\s*)?\]'
            .'|\{(?:\s*"(?:\\\\.|[^"\\\\])*"\s*:\s*(?&val)(?:\s*,\s*"(?:\\\\.|[^"\\\\])*"\s*:\s*(?&val))*\s*)?\}'
            .'|[^,}\]\s]+'
            .')/';

        $scrubbed = preg_replace($pattern, '$1"[REDACTED]"', $text);

        return is_string($scrubbed) ? $scrubbed : $text;
    }

    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): ?Breadcrumb
    {
        $message = $breadcrumb->getMessage();
        if (is_string($message) && $message !== '') {
            $scrubbedMessage = self::scrubText($message);
            if ($scrubbedMessage !== $message) {
                $breadcrumb = $breadcrumb->withMessage($scrubbedMessage);
            }
        }

        foreach ($breadcrumb->getMetadata() as $key => $value) {
            $scrubbed = self::isSensitiveKey((string) $key)
                ? self::REDACTED
                : self::scrubValue($value);

            $breadcrumb = $breadcrumb->withMetadata((string) $key, $scrubbed);
        }

        return $breadcrumb;
    }

    public static function scrubValue(mixed $data): mixed
    {
        if (is_array($data)) {
            $scrubbed = [];
            foreach ($data as $key => $value) {
                if (is_string($key) && self::isSensitiveKey($key)) {
                    $scrubbed[$key] = self::REDACTED;
                } else {
                    $scrubbed[$key] = self::scrubValue($value);
                }
            }

            return $scrubbed;
        }

        if (is_string($data)) {
            return self::scrubText($data);
        }

        return $data;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));

        return in_array($normalized, self::SENSITIVE_KEYS, true);
    }
}
