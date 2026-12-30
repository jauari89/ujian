import React, { useState } from 'react';
import { Clock, MapPin, X } from 'lucide-react';

const locationLabels = {
    granted: 'Diizinkan', denied: 'Izin dicabut', unavailable: 'Lokasi tidak tersedia',
    timeout: 'Lokasi belum ditemukan', unsupported: 'Tidak didukung', not_recorded: 'Belum tercatat',
};

function mapUrl(location) {
    return `https://www.google.com/maps?q=${encodeURIComponent(`${location.latitude},${location.longitude}`)}`;
}

function hasCoordinates(location) {
    return Number.isFinite(location?.latitude) && Number.isFinite(location?.longitude);
}

export function ExamLocationPanel({ location }) {
    return (
        <section className={`exam-location-panel ${location.status === 'granted' ? 'ready' : 'locked'}`} aria-label="Lokasi ujian">
            <strong><MapPin size={17} /> Lokasi ujian wajib aktif</strong>
            <p>{location.message}</p>
            {location.status === 'granted' && <small>Akurasi sekitar ±{Math.round(location.accuracy_m)} m. Lokasi direkam untuk pengawasan ujian.</small>}
            {location.status !== 'granted' && <button type="button" className="btn secondary mini" disabled={location.status === 'checking'} onClick={location.retry}>Aktifkan / coba lokasi lagi</button>}
        </section>
    );
}

export function AutoSubmitCountdown({ remaining, running, submitting, error, onRetry }) {
    if (!running || remaining > 10000) return null;
    const seconds = Math.max(0, Math.ceil(remaining / 1000));

    return (
        <aside className="auto-submit-popup" role="status" aria-live="polite" data-testid="auto-submit-countdown">
            <Clock size={23} />
            <div>
                <strong>{seconds > 0 ? 'Ujian hampir selesai' : error ? 'Pengumpulan sedang dicoba kembali' : 'Mengumpulkan jawaban...'}</strong>
                <p>{seconds > 0 ? 'Jawaban otomatis dikumpulkan saat hitungan mencapai 0.' : error || 'Menyimpan jawaban dan membuka hasil ujian.'}</p>
                {error && <button type="button" className="btn secondary mini" disabled={submitting} onClick={onRetry}>Coba kumpulkan sekarang</button>}
            </div>
            <span className="auto-submit-number" aria-label={`${seconds} detik`}>{seconds}</span>
        </aside>
    );
}

export function AttemptLocationSummary({ location, attemptId, api }) {
    const [open, setOpen] = useState(false);
    const [history, setHistory] = useState(null);
    const [error, setError] = useState('');
    const status = location?.status || 'not_recorded';
    const showHistory = async () => {
        setOpen(true);
        setError('');
        setHistory(null);
        try {
            const data = await api.get(`/api/admin/attempts/${attemptId}/locations`);
            setHistory(data.locations || []);
        } catch (failure) {
            setError(failure.message);
        }
    };

    return (
        <div className="attempt-location-summary">
            <span>{locationLabels[status] || 'Belum tercatat'}</span>
            {hasCoordinates(location) && <a href={mapUrl(location)} target="_blank" rel="noreferrer">Lihat peta · ±{Math.round(location.accuracy_m)} m</a>}
            <button type="button" className="btn secondary mini" onClick={showHistory}>Riwayat lokasi</button>
            {open && (
                <div className="modal-backdrop" onClick={() => setOpen(false)}>
                    <section className="modal-card location-history-modal" role="dialog" aria-modal="true" aria-label="Riwayat lokasi ujian" onClick={(event) => event.stopPropagation()}>
                        <div className="modal-head"><h2>Riwayat lokasi ujian</h2><button type="button" className="btn secondary mini" aria-label="Tutup riwayat lokasi" onClick={() => setOpen(false)}><X size={17} /></button></div>
                        <p className="muted">Koordinat dan akurasi berasal dari perangkat mahasiswa. Waktu pencatatan mengikuti server.</p>
                        {error && <div className="alert error">{error}</div>}
                        {!history && !error && <p>Memuat lokasi...</p>}
                        {history?.length === 0 && <p>Lokasi belum tercatat pada attempt ini.</p>}
                        {history?.map((point) => (
                            <div className="location-history-row" key={point.id}>
                                <strong>{new Date(point.recorded_at).toLocaleString('id-ID')}</strong>
                                <span>{locationLabels[point.status] || point.status}{point.source === 'start' ? ' · Mulai ujian' : ''}</span>
                                {hasCoordinates(point) && <><a href={mapUrl(point)} target="_blank" rel="noreferrer">{point.latitude.toFixed(6)}, {point.longitude.toFixed(6)}</a><small>Akurasi ±{Math.round(point.accuracy_m)} m</small></>}
                            </div>
                        ))}
                    </section>
                </div>
            )}
        </div>
    );
}
