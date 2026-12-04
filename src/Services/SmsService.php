<?php
namespace IsaechSolutions\Sdk\Services;

use IsaechSolutions\Sdk\Client;

class SmsService
{
    public function __construct(private Client $client)
    {}

    /**
     * Send Bulk SMS to one or multiple recipients.
     *
     * Supports:
     * 1. Single recipient string (POST sms/messages):
     *    sendBulk('+263770000000', 'Hello!', 'ISAECH')
     * 2. Single message to multiple recipients (POST sms/messages):
     *    sendBulk(['+263770000000', '+263710000000'], 'Hello all', 'ISAECH')
     * 3. Different messages per recipient via associative map (POST sms/messages/bulk):
     *    sendBulk(['+263770000000' => 'Hi Alice', '+263710000000' => 'Hi Bob'], senderId: 'ISAECH')
     * 4. Structured per-recipient payloads (POST sms/messages/bulk):
     *    sendBulk([
     *        ['phone' => '+263770000000', 'message' => 'Hi Alice'],
     *        ['phone' => '+263710000000', 'message' => 'Hi Bob'],
     *    ], senderId: 'ISAECH')
     * 5. Template placeholders with per-recipient variables (POST sms/messages/bulk):
     *    sendBulk([
     *        '+263770000000' => ['name' => 'Alice', 'code' => '1234'],
     *        '+263710000000' => ['name' => 'Bob', 'code' => '5678'],
     *    ], message: 'Hi {name}, your code is {code}.', senderId: 'ISAECH')
     *
     * @param array|string $recipients Single phone number, list of phone numbers, map of phone => message/data, or list of ['phone' => ..., 'message' => ...] items
     * @param string|null $message Message text or template with {placeholder} tokens (required for single recipient or flat recipient lists)
     * @param string $senderId Verified Sender ID (required by the backend for personalized bulk batches)
     * @return array API response (or batch summary when multiple distinct per-item sender_id values are supplied)
     * @throws \InvalidArgumentException
     */
    public function sendBulk(array|string $recipients, ?string $message = null, string $senderId = ''): array
    {
        if (is_string($recipients)) {
            $recipient = trim($recipients);
            if ($recipient === '') {
                throw new \InvalidArgumentException('Recipient phone number cannot be empty.');
            }

            $recipients = [$recipient];
        }

        if ($recipients === []) {
            throw new \InvalidArgumentException('Recipients array cannot be empty.');
        }

        if ($this->isFlatRecipientList($recipients, $message)) {
            if ($message === null || $message === '') {
                throw new \InvalidArgumentException('Message cannot be empty when sending a single message to recipients.');
            }

            return $this->client->request('POST', 'sms/messages', [
                'json' => [
                    'receivers' => implode(',', array_map(static fn ($recipient): string => trim((string) $recipient), $recipients)),
                    'message'   => $message,
                    'sender_id' => $senderId,
                ],
            ]);
        }

        $groupedBySender = $this->buildBulkPayloadsBySender($recipients, $message, $senderId);

        if (count($groupedBySender) === 1) {
            $batchSenderId = array_key_first($groupedBySender);
            return $this->sendPersonalizedBatch($batchSenderId, $groupedBySender[$batchSenderId]);
        }

        $results         = [];
        $totalRecipients = 0;

        foreach ($groupedBySender as $batchSenderId => $items) {
            $response = $this->sendPersonalizedBatch((string) $batchSenderId, $items);
            $totalRecipients += count($items);

            $results[] = [
                'sender_id' => (string) $batchSenderId,
                'receivers' => $items,
                'response'  => $response,
            ];
        }

        return [
            'total_batches'    => count($results),
            'total_recipients' => $totalRecipients,
            'results'          => $results,
        ];
    }

    /**
     * Dispatch a personalized bulk SMS batch to POST sms/messages/bulk
     *
     * @param string $senderId
     * @param array<int, array{phone: string, message: string}> $receivers
     */
    private function sendPersonalizedBatch(string $senderId, array $receivers): array
    {
        if (trim($senderId) === '') {
            throw new \InvalidArgumentException('Sender ID is required when sending personalized bulk messages.');
        }

        return $this->client->request('POST', 'sms/messages/bulk', [
            'json' => [
                'sender_id' => $senderId,
                'receivers' => array_values($receivers),
            ],
        ]);
    }

    /**
     * Determine whether $recipients represents a flat list of phone numbers
     */
    private function isFlatRecipientList(array $recipients, ?string $message): bool
    {
        foreach ($recipients as $value) {
            if (is_array($value) || is_object($value)) {
                return false;
            }
        }

        if (array_is_list($recipients)) {
            return true;
        }

        if ($message !== null && $message !== '') {
            foreach ($recipients as $key => $_) {
                if (! is_int($key) || $key >= 100000 || $key < 0) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Normalize personalized recipient entries into [['phone' => ..., 'message' => ...], ...] grouped by sender_id
     *
     * @return array<string, array<int, array{phone: string, message: string}>>
     */
    private function buildBulkPayloadsBySender(array $recipients, ?string $defaultMessage, string $defaultSenderId): array
    {
        $grouped = [];

        foreach ($recipients as $key => $entry) {
            if (is_array($entry)) {
                $item = $this->normalizeArrayEntry($key, $entry, $defaultMessage, $defaultSenderId);
            } elseif (is_string($entry) || is_numeric($entry)) {
                if (is_int($key) && $key >= 0 && $key < 100000) {
                    throw new \InvalidArgumentException(
                        "Invalid recipient entry at index {$key}. Expected an array payload or a phone-number key."
                    );
                }

                $phone = trim((string) $key);
                $body  = trim((string) $entry);

                if ($phone === '') {
                    throw new \InvalidArgumentException('Recipient phone number cannot be empty.');
                }

                if ($body === '') {
                    throw new \InvalidArgumentException("Message cannot be empty for recipient '{$phone}'.");
                }

                $item = [
                    'phones'    => [$phone],
                    'message'   => $body,
                    'sender_id' => trim($defaultSenderId),
                ];
            } else {
                throw new \InvalidArgumentException("Unsupported recipient entry type for key '{$key}'.");
            }

            $batchSenderId = $item['sender_id'];
            if ($batchSenderId === '') {
                throw new \InvalidArgumentException(
                    "Sender ID is required for recipient '" . implode(',', $item['phones']) . "'."
                );
            }

            foreach ($item['phones'] as $phone) {
                $grouped[$batchSenderId][] = [
                    'phone'   => $phone,
                    'message' => $item['message'],
                ];
            }
        }

        return $grouped;
    }

    /**
     * Normalize an array-based recipient payload
     */
    private function normalizeArrayEntry(int|string $key, array $entry, ?string $defaultMessage, string $defaultSenderId): array
    {
        $rawPhones = $entry['phone']
            ?? $entry['to']
            ?? $entry['receiver']
            ?? $entry['recipient']
            ?? $entry['receivers']
            ?? null;

        if ($rawPhones === null) {
            if (is_string($key) || $key >= 100000) {
                $rawPhones = (string) $key;
            } else {
                throw new \InvalidArgumentException("Missing recipient phone number at index {$key}.");
            }
        }

        $phones = is_array($rawPhones)
            ? array_values(array_filter(array_map(static fn ($r): string => trim((string) $r), $rawPhones), static fn (string $r): bool => $r !== ''))
            : [trim((string) $rawPhones)];

        $phones = array_values(array_filter($phones, static fn (string $r): bool => $r !== ''));

        if ($phones === []) {
            throw new \InvalidArgumentException("Recipient phone number cannot be empty at key '{$key}'.");
        }

        $senderId = trim((string) ($entry['sender_id'] ?? $entry['senderId'] ?? $defaultSenderId));
        $template = array_key_exists('message', $entry) ? (string) $entry['message'] : ($defaultMessage ?? '');
        $message  = trim($this->interpolateTemplate($template, $entry));

        if ($message === '') {
            throw new \InvalidArgumentException("Missing message for recipient '" . implode(',', $phones) . "'.");
        }

        return [
            'phones'    => $phones,
            'message'   => $message,
            'sender_id' => $senderId,
        ];
    }

    /**
     * Replace {placeholder} tokens in a message template using scalar values from the entry
     */
    private function interpolateTemplate(string $template, array $data): string
    {
        $replacements = [];
        foreach ($data as $k => $v) {
            if ($k === 'message' || $k === 'receivers' || $k === 'sender_id' || $k === 'senderId' || ! is_scalar($v)) {
                continue;
            }
            $replacements['{' . $k . '}'] = (string) $v;
        }

        return $replacements === [] ? $template : strtr($template, $replacements);
    }

    /**
     * Get the status/delivery report of a specific message
     */
    private function getDeliveryReport(string $messageId): array
    {
        return $this->client->request('GET', "sms/messages/reports/{$messageId}");
    }

    /**
     * Fetch transmission history with optional pagination
     */
    public function getHistory(int $page = 1, int $limit = 50): array
    {
        return $this->client->request('GET', 'sms/messages/history', [
            'query' => [
                'page'  => $page,
                'limit' => $limit,
            ],
        ]);
    }
}
