export type ClientGeofenceStatus = 'inside' | 'outside' | 'field_duty_ready' | 'accuracy_too_low' | 'unavailable';

export interface ClientGeofenceAssessment {
  status: ClientGeofenceStatus;
  canScan: boolean;
  distanceMeters: number | null;
  message: string;
}

const EARTH_RADIUS_METERS = 6371000;

function toRadians(deg: number): number {
  return (deg * Math.PI) / 180;
}

export function haversineDistanceMeters(lat1: number, lng1: number, lat2: number, lng2: number): number {
  const dLat = toRadians(lat2 - lat1);
  const dLng = toRadians(lng2 - lng1);
  const rLat1 = toRadians(lat1);
  const rLat2 = toRadians(lat2);

  const sinLat = Math.sin(dLat / 2);
  const sinLng = Math.sin(dLng / 2);
  const a = sinLat * sinLat + Math.cos(rLat1) * Math.cos(rLat2) * sinLng * sinLng;
  const clampedA = Math.min(1, Math.max(0, a));
  const c = 2 * Math.asin(Math.sqrt(clampedA));

  return Math.round(c * EARTH_RADIUS_METERS * 100) / 100;
}

export function formatDistanceLabel(meters: number | null): string {
  if (meters === null || !Number.isFinite(meters)) return '-';
  if (meters < 1000) return `${Math.round(meters)} m`;
  return `${(meters / 1000).toFixed(2)} km`;
}

export function evaluateClientGeofence(params: {
  userLat: number | null;
  userLng: number | null;
  accuracyMeters: number | null;
  targetLat: string | number | null;
  targetLng: string | number | null;
  radiusMeters: number;
  maxAccuracyMeters: number;
  requireStrictGeofence: boolean;
  locationName?: string;
  attendanceMode?: 'office' | 'field_duty';
}): ClientGeofenceAssessment {
  if (
    params.userLat === null ||
    params.userLng === null ||
    params.targetLat === null ||
    params.targetLng === null
  ) {
    return {
      status: 'unavailable',
      canScan: false,
      distanceMeters: null,
      message: 'Koordinat GPS Anda belum terbaca. Aktifkan izin lokasi HP terlebih dahulu.',
    };
  }

  const targetLatNum = Number(params.targetLat);
  const targetLngNum = Number(params.targetLng);
  if (!Number.isFinite(targetLatNum) || !Number.isFinite(targetLngNum)) {
    return {
      status: 'unavailable',
      canScan: false,
      distanceMeters: null,
      message: 'Koordinat lokasi kantor belum tersedia.',
    };
  }

  const distance = haversineDistanceMeters(params.userLat, params.userLng, targetLatNum, targetLngNum);
  const acc = params.accuracyMeters ?? 0;

  if (!Number.isFinite(acc) || acc <= 0 || acc > params.maxAccuracyMeters) {
    return {
      status: 'accuracy_too_low',
      canScan: false,
      distanceMeters: distance,
      message: `Akurasi GPS saat ini (${Math.round(acc)} m) melebihi batas maksimal ${params.maxAccuracyMeters} m. Pindah ke area terbuka lalu segarkan GPS.`,
    };
  }

  const locLabel = params.locationName || 'lokasi kantor';
  if (distance > params.radiusMeters && params.requireStrictGeofence) {
    if (params.attendanceMode === 'field_duty') {
      return {
        status: 'field_duty_ready',
        canScan: true,
        distanceMeters: distance,
        message: `Mode Dinas Luar aktif: GPS lapangan tercatat (${formatDistanceLabel(distance)} dari ${locLabel}).`,
      };
    }

    return {
      status: 'outside',
      canScan: false,
      distanceMeters: distance,
      message: `Di luar radius ${locLabel}: posisi Anda berjarak ${formatDistanceLabel(distance)} (maks ${params.radiusMeters} m).`,
    };
  }

  return {
    status: 'inside',
    canScan: true,
    distanceMeters: distance,
    message: `Siap absen: di dalam radius ${locLabel} (${formatDistanceLabel(distance)} dari batas ${params.radiusMeters} m).`,
  };
}

export function stopMediaStream(stream: MediaStream | null): void {
  if (!stream) return;
  for (const track of stream.getTracks()) {
    try {
      track.stop();
    } catch {
      /* ignore track stop error on mobile teardown */
    }
  }
}
