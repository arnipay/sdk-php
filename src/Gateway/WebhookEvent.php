<?php

namespace Arnipay\Gateway;

use ArrayAccess;

/**
 * Webhook payload delivered by the gateway.
 *
 * Shape (all fields inside `data` may be null where noted in the README):
 * {
 *   "event": "payment.completed",
 *   "data": {
 *     "id": 12345, "payment_id": 12345, "link_id": "uuid-or-null",
 *     "amount": 150000, "status": "paid", "payment_method": "qr",
 *     "payment_date": "2025-03-10T15:30:40.000000Z" | null,
 *     "reference": "ORDER-1001" | null
 *   },
 *   "timestamp": 1741620645,   // Unix time, integer
 *   "commerce_id": 456
 * }
 */
class WebhookEvent implements ArrayAccess
{
    public const COMPLETED = 'payment.completed';
    public const PENDING = 'payment.pending';
    public const FAILED = 'payment.failed';
    public const CANCELLED = 'payment.cancelled';
    public const EXPIRED = 'payment.expired';
    public const VOIDED = 'payment.voided';
    public const VOID_PENDING = 'payment.void_pending';
    public const CHARGEBACK_PENDING = 'payment.chargeback_pending';
    public const REFUNDED = 'payment.refunded';
    public const REFUND_PENDING = 'payment.refund_pending';

    /**
     * @var array
     */
    protected $data;

    /**
     * @param array $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function getType(): ?string
    {
        return $this->data['event'] ?? null;
    }

    /**
     * True only for payment.completed.
     * A refund is payment.refunded or payment.refund_pending, not a collected payment.
     */
    public function isPaid(): bool
    {
        return $this->getType() === self::COMPLETED;
    }

    /**
     * True for payment.failed, payment.cancelled and payment.expired.
     * These are final for that attempt only: the shopper may retry the same
     * payment link, which produces a new payment with its own events.
     */
    public function isFailed(): bool
    {
        return in_array($this->getType(), [self::FAILED, self::CANCELLED, self::EXPIRED], true);
    }

    /**
     * True only for payment.refunded (refund finished).
     * payment.refund_pending is not included: the refund has not completed yet.
     */
    public function isRefunded(): bool
    {
        return $this->getType() === self::REFUNDED;
    }

    /**
     * Look up a field from data first, then top-level payload.
     *
     * @param string $name
     * @return mixed
     */
    public function get(string $name)
    {
        if ($name === 'type') {
            return $this->getType();
        }

        if (isset($this->data['data']) && is_array($this->data['data']) && array_key_exists($name, $this->data['data'])) {
            return $this->data['data'][$name];
        }

        if (array_key_exists($name, $this->data)) {
            return $this->data[$name];
        }

        return null;
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function __get($name)
    {
        return $this->get($name);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * Mirrors get(): a key counts as present if it is in data or at the top level.
     *
     * @param mixed $offset
     * @return bool
     */
    public function offsetExists($offset): bool
    {
        if (isset($this->data['data']) && is_array($this->data['data']) && array_key_exists($offset, $this->data['data'])) {
            return true;
        }

        return array_key_exists($offset, $this->data);
    }

    /**
     * @param mixed $offset
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->data[$offset] ?? null;
    }

    public function offsetSet($offset, $value): void
    {
        if ($offset === null) {
            $this->data[] = $value;
            return;
        }

        $this->data[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->data[$offset]);
    }
}
