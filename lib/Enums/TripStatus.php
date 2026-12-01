<?php

enum TripStatus: string
{
    case Planned = 'planned';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    /**
     * Возвращает все статусы рейса, кроме отменённого.
     *
     * @return array<self>
     */
    public static function successfulStatuses(): array
    {
        return [
            self::Planned,
            self::Shipped,
            self::Delivered,
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'Запланирован',
            self::Shipped => 'В пути',
            self::Delivered => 'Доставлен',
            self::Cancelled => 'Отменён',
        };
    }
}
