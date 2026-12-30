const messages = {
    denied: 'Izin lokasi wajib diaktifkan. Izinkan lokasi untuk situs ini, lalu coba lagi.',
    unavailable: 'Lokasi perangkat belum tersedia. Aktifkan layanan lokasi lalu coba lagi.',
    timeout: 'Pencarian lokasi terlalu lama. Pastikan layanan lokasi aktif lalu coba lagi.',
    unsupported: 'Browser ini belum mendukung lokasi. Gunakan browser yang mendukung lokasi untuk ujian.',
};

export function locationFailure(status) {
    const error = new Error(messages[status] || messages.unavailable);
    error.locationStatus = status;
    return error;
}

export function requestExamLocation(geolocation = globalThis.navigator?.geolocation) {
    if (!geolocation?.getCurrentPosition) return Promise.reject(locationFailure('unsupported'));

    return new Promise((resolve, reject) => {
        geolocation.getCurrentPosition((position) => {
            const { latitude, longitude, accuracy } = position.coords;
            if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
                || !Number.isFinite(longitude) || longitude < -180 || longitude > 180
                || !Number.isFinite(accuracy) || accuracy < 0 || accuracy > 10000000) {
                reject(locationFailure('unavailable'));
                return;
            }
            resolve({ status: 'granted', latitude, longitude, accuracy_m: accuracy });
        }, (error) => {
            reject(locationFailure(({ 1: 'denied', 2: 'unavailable', 3: 'timeout' })[error.code] || 'unavailable'));
        }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
    });
}
