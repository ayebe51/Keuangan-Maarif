<?php

namespace App\Domain\Payroll\Support;

use InvalidArgumentException;

/**
 * Isolated non-monetary geodesic helper for strict GPS geofencing.
 * Intentionally separated from monetary BCMath/Money accounting services.
 */
class GeofenceCalculator
{
    public const EARTH_RADIUS_METERS = 6371000;

    /**
     * Validates decimal GPS coordinates and normalizes them to 7 decimal places.
     *
     * @return array{latitude: string, longitude: string}
     */
    public static function validateCoordinates(string|int|float $latitude, string|int|float $longitude): array
    {
        $latStr = trim((string) $latitude);
        $lngStr = trim((string) $longitude);

        if (! preg_match('/^-?\d{1,2}(\.\d+)?$/', $latStr) && ! preg_match('/^-?\d{1,3}(\.\d+)?$/', $latStr)) {
            throw new InvalidArgumentException('Format koordinat lintang (latitude) tidak valid.');
        }
        if (! preg_match('/^-?\d{1,3}(\.\d+)?$/', $lngStr)) {
            throw new InvalidArgumentException('Format koordinat bujur (longitude) tidak valid.');
        }

        $latNorm = bcadd($latStr, '0', 7);
        $lngNorm = bcadd($lngStr, '0', 7);

        if (bccomp($latNorm, '-90.0000000', 7) < 0 || bccomp($latNorm, '90.0000000', 7) > 0) {
            throw new InvalidArgumentException('Koordinat lintang (latitude) harus di antara -90 dan 90.');
        }

        if (bccomp($lngNorm, '-180.0000000', 7) < 0 || bccomp($lngNorm, '180.0000000', 7) > 0) {
            throw new InvalidArgumentException('Koordinat bujur (longitude) harus di antara -180 dan 180.');
        }

        return [
            'latitude' => $latNorm,
            'longitude' => $lngNorm,
        ];
    }

    /**
     * Computes great-circle Haversine distance in meters formatted to 2 decimal places.
     */
    public static function distanceMeters(string $lat1, string $lng1, string $lat2, string $lng2): string
    {
        $first = self::validateCoordinates($lat1, $lng1);
        $second = self::validateCoordinates($lat2, $lng2);

        $latFrom = deg2rad(0 + $first['latitude']);
        $lonFrom = deg2rad(0 + $first['longitude']);
        $latTo = deg2rad(0 + $second['latitude']);
        $lonTo = deg2rad(0 + $second['longitude']);

        $latDelta = $latTo - $latFrom;
        $lonDelta = $lonTo - $lonFrom;

        $sinLat = sin($latDelta / 2);
        $sinLon = sin($lonDelta / 2);
        $a = ($sinLat * $sinLat) + cos($latFrom) * cos($latTo) * ($sinLon * $sinLon);
        $a = min(1, max(0, $a));
        $angle = 2 * asin(sqrt($a));

        $distance = $angle * self::EARTH_RADIUS_METERS;

        return number_format($distance, 2, '.', '');
    }

    public static function isWithinRadius(string $distanceMeters, int $radiusMeters): bool
    {
        return bccomp($distanceMeters, (string) $radiusMeters, 2) <= 0;
    }
}
