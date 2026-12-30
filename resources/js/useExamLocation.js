import { useEffect, useRef, useState } from 'react';
import { locationFailure, requestExamLocation } from './examLocation';

export default function useExamLocation(api, attemptId, enabled) {
    const [state, setState] = useState({ status: 'checking', message: 'Meminta izin lokasi ujian...' });
    const retryRef = useRef(() => {});

    useEffect(() => {
        if (!enabled || !attemptId) return undefined;
        let cancelled = false;
        let generation = 0;
        let operation = null;
        let permission = null;
        let permissionListener = null;

        const recordFailure = async (error) => {
            if (cancelled) return;
            setState({ status: error.locationStatus, message: error.message });
            try {
                await api.post(`/api/attempts/${attemptId}/location`, { location: { status: error.locationStatus } });
            } catch { /* Retry remains available when the connection returns. */ }
        };

        const refresh = async () => {
            if (cancelled) return;
            if (operation) return operation;
            const current = ++generation;
            setState((previous) => previous.status === 'granted' ? previous : { status: 'checking', message: 'Meminta izin lokasi ujian...' });
            operation = (async () => {
                try {
                    const location = await requestExamLocation();
                    if (cancelled || current !== generation) return;
                    const data = await api.post(`/api/attempts/${attemptId}/location`, { location });
                    if (!cancelled && current === generation) {
                        setState({ ...location, recorded_at: data.location?.recorded_at, message: 'Lokasi aktif dan tercatat selama ujian.' });
                    }
                } catch (error) {
                    if (cancelled || current !== generation) return;
                    if (error.locationStatus) {
                        await recordFailure(error);
                    } else {
                        setState((previous) => ({
                            ...previous,
                            status: previous.status === 'granted' ? 'granted' : 'sync_error',
                            message: 'Lokasi belum tersinkron. Periksa koneksi lalu coba lagi.',
                        }));
                    }
                } finally {
                    if (current === generation) operation = null;
                }
            })();
            return operation;
        };

        retryRef.current = refresh;
        refresh();
        const interval = setInterval(refresh, 60000);
        globalThis.navigator?.permissions?.query({ name: 'geolocation' }).then((result) => {
            if (cancelled) return;
            permission = result;
            permissionListener = () => {
                if (permission.state !== 'granted') {
                    generation += 1;
                    operation = null;
                    recordFailure(locationFailure('denied'));
                } else if (permission.state === 'granted') {
                    refresh();
                }
            };
            permission.addEventListener('change', permissionListener);
        }).catch(() => {});

        return () => {
            cancelled = true;
            generation += 1;
            clearInterval(interval);
            permission?.removeEventListener('change', permissionListener);
            retryRef.current = () => {};
        };
    }, [api, attemptId, enabled]);

    return { ...state, retry: () => retryRef.current() };
}
