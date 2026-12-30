import { academicYearLabel } from './academicYear';
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Check, ChevronLeft, ChevronRight, Download, FileUp, Pencil, Plus, RotateCcw, Trash2, X } from 'lucide-react';

const emptyForm = { nrp: '', name: '', email: '', class_name: '', admission_year: '', password: '' };
const programOf = (student) => (student.class_name || '').match(/\b(MMB|TRM)\b/i)?.[1].toUpperCase() || ((student.class_name || '').trim() ? 'Lainnya' : 'Belum diisi');
const incomplete = (student) => !student.class_name?.trim() || student.admission_year == null || !/^\d{10}$/.test(student.nrp || '');

export default function AdminStudents({ api, classLabel }) {
    const [students, setStudents] = useState([]);
    const [classes, setClasses] = useState([]);
    const [loaded, setLoaded] = useState(false);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const [errors, setErrors] = useState({});
    const [panel, setPanel] = useState('');
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [filters, setFilters] = useState({ search: '', class: '', year: '', program: '', status: '' });
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(20);
    const [selected, setSelected] = useState([]);
    const [bulk, setBulk] = useState({ useClass: false, useYear: false, class_name: '', admission_year: '' });
    const [bulkReview, setBulkReview] = useState(null);
    const [file, setFile] = useState(null);
    const [defaults, setDefaults] = useState({ class_name: '', admission_year: '' });
    const [preview, setPreview] = useState(null);
    const [previewPage, setPreviewPage] = useState(1);
    const [previewErrorsOnly, setPreviewErrorsOnly] = useState(false);
    const [importProgress, setImportProgress] = useState(0);
    const formRef = useRef(null);
    const fileRef = useRef(null);

    const resetNotice = () => { setError(''); setErrors({}); setMessage(''); };
    const showError = (err) => { setError(err.message); setErrors(err.errors || {}); };
    const loadStudents = async () => {
        const data = await api.get('/api/admin/students');
        setStudents(data.students || []);
        setClasses([...new Set([...(data.classes || []), '2 MMB A', '2 MMB B', '3 MMB A', '3 MMB B', 'TRM'])].sort());
        setLoaded(true);
        setSelected([]);
        setBulkReview(null);
    };
    useEffect(() => { loadStudents().catch(showError); }, []);
    useEffect(() => { setPage(1); }, [filters, pageSize]);
    useEffect(() => { setPreviewPage(1); }, [preview, previewErrorsOnly]);

    const years = useMemo(() => [...new Set(students.map((s) => s.admission_year).filter((year) => year != null))].sort((a, b) => b - a), [students]);
    const programs = useMemo(() => [...new Set(students.map(programOf))].sort(), [students]);
    const filtered = useMemo(() => students.filter((student) => {
        if (filters.class === 'empty' ? !!student.class_name : filters.class && student.class_name !== filters.class) return false;
        if (filters.year === 'empty' ? student.admission_year != null : filters.year && String(student.admission_year) !== filters.year) return false;
        if (filters.program && programOf(student) !== filters.program) return false;
        if (filters.status === 'incomplete' && !incomplete(student)) return false;
        if (filters.status === 'never' && student.has_logged_in) return false;
        if (filters.status === 'attempts' && !student.attempts_count) return false;
        const keyword = filters.search.trim().toLowerCase();
        return !keyword || [student.nrp, student.name, student.email, classLabel(student)].some((v) => String(v || '').toLowerCase().includes(keyword));
    }), [students, filters]);
    const pages = Math.max(1, Math.ceil(filtered.length / pageSize));
    const currentPage = Math.min(page, pages);
    const paged = filtered.slice((currentPage - 1) * pageSize, currentPage * pageSize);
    const selectedStudents = students.filter((student) => selected.includes(student.id));
    const allPageSelected = paged.length > 0 && paged.every((student) => selected.includes(student.id));
    const summary = [
        ['Total mahasiswa', students.length, ''],
        ['Belum memiliki kelas', students.filter((s) => !s.class_name?.trim()).length, 'class'],
        ['Angkatan belum diisi', students.filter((s) => s.admission_year == null).length, 'year'],
        ['Belum pernah login', students.filter((s) => !s.has_logged_in).length, 'never'],
    ];
    const setFilter = (key, value) => setFilters((old) => ({ ...old, [key]: value }));
    const togglePanel = (name) => { resetNotice(); setPanel(panel === name ? '' : name); setEditing(null); setForm(emptyForm); setPreview(null); };
    const startEdit = (student) => {
        resetNotice(); setEditing(student); setPanel('form');
        setForm({ ...emptyForm, ...Object.fromEntries(Object.keys(emptyForm).map((key) => [key, key === 'password' ? '' : key === 'admission_year' ? academicYearLabel(student[key], '') : String(student[key] ?? '')])) });
        requestAnimationFrame(() => formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    };
    const submitForm = async (event) => {
        event.preventDefault(); resetNotice(); setBusy(true);
        try {
            const payload = { nrp: form.nrp.trim(), name: form.name.trim(), email: form.email.trim() || null, class_name: form.class_name.trim() || null, admission_year: form.admission_year.trim() || null };
            if (form.password) payload.password = form.password;
            if (editing) payload.version = editing.version;
            const result = await api.post(editing ? `/api/admin/students/${editing.id}` : '/api/admin/students', payload);
            setMessage(result.message); setPanel(''); setEditing(null); setForm(emptyForm); await loadStudents();
        } catch (err) { showError(err); } finally { setBusy(false); }
    };
    const deleteStudent = async (student) => {
        if (!confirm(`Hapus ${student.name} (${student.nrp})? Akun akan dihapus permanen.`)) return;
        resetNotice(); setBusy(true);
        try { const result = await api.delete(`/api/admin/students/${student.id}`); await loadStudents(); setMessage(result.message); }
        catch (err) { showError(err); } finally { setBusy(false); }
    };
    const download = async (path, name, payload) => {
        resetNotice(); setBusy(true);
        try {
            const response = await fetch(path, { method: payload ? 'POST' : 'GET', credentials: 'include', headers: { Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/json', ...(api.xsrfToken() ? { 'X-XSRF-TOKEN': api.xsrfToken() } : {}), ...(payload ? { 'Content-Type': 'application/json' } : {}) }, ...(payload ? { body: JSON.stringify(payload) } : {}) });
            if (!response.ok) { const body = await response.json(); throw Object.assign(new Error(body.message || 'Unduhan gagal.'), { errors: body.errors }); }
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a'); link.href = url; link.download = name; document.body.appendChild(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch (err) { showError(err); } finally { setBusy(false); }
    };
    const previewImport = async (event) => {
        event.preventDefault(); resetNotice(); setBusy(true); setPreview(null); setImportProgress(0);
        try {
            const body = new FormData(); body.append('file', file);
            if (defaults.class_name.trim()) body.append('class_name', defaults.class_name.trim());
            if (defaults.admission_year) body.append('admission_year', defaults.admission_year);
            setPreview(await api.post('/api/admin/students/import/preview', body)); setPreviewErrorsOnly(false);
        } catch (err) { showError(err); } finally { setBusy(false); }
    };
    const commitImport = async () => {
        resetNotice(); setBusy(true);
        try {
            let result;
            do {
                result = await api.post('/api/admin/students/import/commit', { token: preview.token });
                setImportProgress(result.processed);
            } while (!result.complete);
            // Consume the token immediately, even if reloading the list fails.
            setPreview(null); setFile(null); if (fileRef.current) fileRef.current.value = '';
            await loadStudents(); setMessage(result.message); setPanel('');
        } catch (err) { showError(err); } finally { setBusy(false); }
    };
    const reviewBulk = (event) => {
        event.preventDefault(); resetNotice();
        if (!bulk.useClass && !bulk.useYear) { setError('Pilih kelas atau angkatan yang ingin diubah.'); return; }
        setBulkReview({ ids: selectedStudents.map((s) => s.id), names: selectedStudents.map((s) => `${s.name} (${s.nrp})`), changes: { ...(bulk.useClass ? { class_name: bulk.class_name.trim() || null } : {}), ...(bulk.useYear ? { admission_year: bulk.admission_year.trim() || null } : {}) }, versions: Object.fromEntries(selectedStudents.map((s) => [s.id, s.version])) });
    };
    const applyBulk = async () => {
        resetNotice(); setBusy(true);
        try { const result = await api.post('/api/admin/students/bulk-update', { student_ids: bulkReview.ids, versions: bulkReview.versions, ...bulkReview.changes }); setBulkReview(null); setMessage(result.message); await loadStudents(); }
        catch (err) { showError(err); setBulkReview(null); } finally { setBusy(false); }
    };
    const fieldError = (field) => errors[field] && <span className="student-field-error" role="alert">{errors[field].join(' ')}</span>;
    const previewRows = preview ? preview.rows.filter((row) => !previewErrorsOnly || row.status === 'invalid') : [];
    const previewPages = Math.max(1, Math.ceil(previewRows.length / 20));
    const safePreviewPage = Math.min(previewPage, previewPages);

    return <div className="admin-students student-manager">
        <section className="admin-titlebar">
            <div><h1>Kelola Mahasiswa</h1><p className="muted">Tambah akun, periksa data, dan atur kelas serta angkatan.</p></div>
            <div className="student-actions">
                <button className="btn primary" disabled={busy} onClick={() => togglePanel('form')}><Plus size={17} /> Tambah mahasiswa</button>
                <button className="btn secondary" disabled={busy} onClick={() => togglePanel('import')}><FileUp size={17} /> Impor Excel/CSV</button>
            </div>
        </section>
        {message && <div className="alert" role="status">{message}</div>}
        {error && <div className="alert error" role="alert">{error}{Object.entries(errors).filter(([key]) => !['nrp','name','email','class_name','admission_year','password'].includes(key) || panel !== 'form').map(([key, values]) => <div key={key}>{values.join(' ')}</div>)}</div>}
        <div className="student-summary">
            {summary.map(([label, count, action]) => <button type="button" className="panel student-summary-card" key={label} disabled={!loaded || busy} onClick={() => setFilters({ search: '', program: '', class: action === 'class' ? 'empty' : '', year: action === 'year' ? 'empty' : '', status: action === 'never' ? 'never' : '' })}><span>{label}</span><strong>{loaded ? count : '…'}</strong></button>)}
        </div>
        <datalist id="student-class-options">{classes.map((name) => <option key={name} value={name} />)}</datalist>

        {panel === 'form' && <section className="panel student-entry" ref={formRef} aria-label={editing ? 'Edit mahasiswa' : 'Tambah mahasiswa'}>
            <div className="section-head"><div><h2>{editing ? `Edit ${editing.name}` : 'Tambah mahasiswa baru'}</h2><p className="muted">NRP harus 10 digit. Password awal sama dengan NRP bila dikosongkan.</p></div><button className="btn secondary mini" disabled={busy} onClick={() => setPanel('')}><X size={16} /> Tutup</button></div>
            <form onSubmit={submitForm}>
                <div className="student-form-grid">
                    <div className="field"><label htmlFor="student-nrp">NRP</label><input id="student-nrp" value={form.nrp} onChange={(e) => setForm({ ...form, nrp: e.target.value })} inputMode="numeric" pattern="[0-9]{10}" minLength={10} maxLength={10} placeholder="0000000001" required aria-invalid={!!errors.nrp} />{fieldError('nrp')}</div>
                    <div className="field"><label htmlFor="student-name">Nama lengkap</label><input id="student-name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} maxLength={255} required aria-invalid={!!errors.name} />{fieldError('name')}</div>
                    <div className="field"><label htmlFor="student-email">Email (opsional)</label><input id="student-email" type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} maxLength={255} aria-invalid={!!errors.email} />{fieldError('email')}</div>
                    <div className="field"><label htmlFor="student-class">Kelas / prodi</label><input id="student-class" list="student-class-options" value={form.class_name} onChange={(e) => setForm({ ...form, class_name: e.target.value })} placeholder="2 MMB A atau TRM" maxLength={100} /><small className="muted">Isi kelas tanpa tahun. Pilihan kelas menentukan akses mata kuliah.</small>{fieldError('class_name')}</div>
                    <div className="field"><label htmlFor="student-year">Angkatan / tahun ajaran</label><input id="student-year" type="text" pattern="[0-9]{4}(/[0-9]{4})?" maxLength={9} value={form.admission_year} onChange={(e) => setForm({ ...form, admission_year: e.target.value })} placeholder="2026/2027" />{fieldError('admission_year')}</div>
                    <div className="field"><label htmlFor="student-password">{editing ? 'Password baru (opsional)' : 'Password awal (opsional)'}</label><input id="student-password" type="password" autoComplete="new-password" minLength={6} maxLength={72} value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} /><small className="muted">{editing ? 'Kosongkan agar password tetap sama.' : 'Kosongkan untuk menggunakan NRP.'}</small>{fieldError('password')}</div>
                </div>
                <div className="student-actions"><button className="btn primary" disabled={busy}><Check size={17} /> {busy ? 'Menyimpan…' : editing ? 'Simpan perubahan' : 'Simpan mahasiswa'}</button><button type="button" className="btn secondary" disabled={busy} onClick={() => setPanel('')}>Batal</button></div>
            </form>
        </section>}

        {panel === 'import' && <section className="panel student-entry" aria-label="Impor mahasiswa">
            <div className="section-head"><div><h2>Impor mahasiswa baru</h2><p className="muted">Periksa file terlebih dahulu. NRP terdaftar akan dilewati; akun lama tetap tersimpan.</p></div><button className="btn secondary" disabled={busy} onClick={() => download('/api/admin/students/template', 'template-mahasiswa.xlsx')}><Download size={16} /> Unduh template</button></div>
            <form onSubmit={previewImport}>
                <div className="student-form-grid">
                    <div className="field"><label htmlFor="student-file">File Excel atau CSV</label><input ref={fileRef} id="student-file" disabled={busy} type="file" accept=".xlsx,.xls,.csv,.txt" required onChange={(e) => { setFile(e.target.files[0] || null); setPreview(null); }} /><small className="muted">Maksimal 5 MB / 1.000 mahasiswa. NRP berformat teks, bukan formula.</small></div>
                    <div className="field"><label htmlFor="import-class">Kelas untuk kolom kosong (opsional)</label><input id="import-class" list="student-class-options" disabled={busy} value={defaults.class_name} onChange={(e) => { setDefaults({ ...defaults, class_name: e.target.value }); setPreview(null); }} maxLength={100} /></div>
                    <div className="field"><label htmlFor="import-year">Angkatan untuk kolom kosong (opsional)</label><input id="import-year" type="text" pattern="[0-9]{4}(/[0-9]{4})?" maxLength={9} placeholder="2026/2027" disabled={busy} value={defaults.admission_year} onChange={(e) => { setDefaults({ ...defaults, admission_year: e.target.value }); setPreview(null); }} /></div>
                </div>
                <button className="btn primary" disabled={busy || !file}><FileUp size={17} /> {busy ? 'Memproses…' : 'Periksa dan tampilkan pratinjau'}</button>
            </form>
            {preview && <div className="student-import-preview">
                <div className="section-head"><div><h3>Hasil pemeriksaan</h3><p>{preview.summary.new} mahasiswa baru · {preview.summary.existing} NRP terdaftar dilewati · {preview.summary.invalid} baris perlu diperbaiki</p></div><label className="check-row"><input type="checkbox" checked={previewErrorsOnly} onChange={(e) => setPreviewErrorsOnly(e.target.checked)} /> Hanya baris bermasalah</label></div>
                <div className="table-wrap"><table><thead><tr><th>Baris</th><th>NRP / nama</th><th>Kelas</th><th>Angkatan</th><th>Hasil</th></tr></thead><tbody>
                    {previewRows.slice((safePreviewPage - 1) * 20, safePreviewPage * 20).map((row) => <tr key={row.line}><td>{row.line}</td><td><strong>{row.nrp || '—'}</strong><div>{row.name || '—'}</div></td><td>{row.class_name || 'Belum diisi'}</td><td>{academicYearLabel(row.admission_year)}</td><td><span className={`status-pill mini ${row.status === 'invalid' ? 'closed' : 'open'}`}>{row.status === 'new' ? 'Baru' : row.status === 'existing' ? 'Dilewati' : 'Perlu diperbaiki'}</span><div>{row.errors.length ? row.errors.join(' ') : row.note}</div></td></tr>)}
                    {!previewRows.length && <tr><td colSpan="5">Tidak ada baris bermasalah.</td></tr>}
                </tbody></table></div>
                {previewPages > 1 && <div className="student-pagination"><button className="btn secondary mini" disabled={safePreviewPage <= 1} onClick={() => setPreviewPage(safePreviewPage - 1)}>Sebelumnya</button><span>{safePreviewPage} / {previewPages}</span><button className="btn secondary mini" disabled={safePreviewPage >= previewPages} onClick={() => setPreviewPage(safePreviewPage + 1)}>Berikutnya</button></div>}
                <p className="muted">{preview.can_commit ? 'Pratinjau berlaku 15 menit. Hanya mahasiswa baru yang akan disimpan; password awal sama dengan NRP.' : preview.summary.invalid ? 'Perbaiki semua baris bermasalah lalu unggah ulang. Data belum disimpan.' : 'Semua NRP sudah terdaftar. Tidak ada akun baru untuk ditambahkan.'}</p>
                {importProgress > 0 && <p role="status">{importProgress} dari {preview.summary.new} mahasiswa baru sudah disimpan.{!busy && ' Jika impor terhenti, lanjutkan dengan tombol di bawah.'}</p>}
                <button className="btn primary" disabled={busy || !preview.can_commit} onClick={commitImport}><Check size={17} /> {busy ? `Menyimpan ${importProgress} / ${preview.summary.new}…` : importProgress ? 'Lanjutkan impor' : `Simpan ${preview.summary.new} mahasiswa baru`}</button>
            </div>}
        </section>}

        <section className="panel">
            <div className="section-head"><div><h2>Daftar mahasiswa</h2><p className="muted">{loaded ? `${filtered.length} dari ${students.length} mahasiswa tampil` : 'Memuat data…'}</p></div><div className="student-actions"><button className="btn secondary mini" disabled={busy} onClick={async () => { resetNotice(); setBusy(true); try { await loadStudents(); } catch (err) { showError(err); } finally { setBusy(false); } }}><RotateCcw size={15} /> Muat ulang</button><button className="btn secondary mini" disabled={busy || !filtered.length} onClick={() => download('/api/admin/students/export', 'daftar-mahasiswa.xlsx', { student_ids: filtered.map((s) => s.id) })}><Download size={15} /> Ekspor hasil filter</button></div></div>
            <div className="student-filter-grid">
                <div className="field"><label htmlFor="student-search">Cari mahasiswa</label><input id="student-search" placeholder="Nama, NRP, atau email" value={filters.search} onChange={(e) => setFilter('search', e.target.value)} /></div>
                <div className="field"><label htmlFor="filter-program">Prodi / kelompok</label><select id="filter-program" value={filters.program} onChange={(e) => setFilter('program', e.target.value)}><option value="">Semua prodi</option>{programs.map((name) => <option key={name}>{name}</option>)}</select></div>
                <div className="field"><label htmlFor="filter-class">Kelas</label><select id="filter-class" value={filters.class} onChange={(e) => setFilter('class', e.target.value)}><option value="">Semua kelas</option>{classes.map((name) => <option key={name}>{name}</option>)}<option value="empty">Belum memiliki kelas</option></select></div>
                <div className="field"><label htmlFor="filter-year">Angkatan</label><select id="filter-year" value={filters.year} onChange={(e) => setFilter('year', e.target.value)}><option value="">Semua angkatan</option>{years.map((year) => <option key={year} value={year}>{academicYearLabel(year)}</option>)}<option value="empty">Belum diisi</option></select></div>
                <div className="field"><label htmlFor="filter-status">Kelengkapan / aktivitas</label><select id="filter-status" value={filters.status} onChange={(e) => setFilter('status', e.target.value)}><option value="">Semua mahasiswa</option><option value="incomplete">Data perlu dilengkapi</option><option value="never">Belum pernah login</option><option value="attempts">Memiliki riwayat ujian</option></select></div>
            </div>
            {Object.values(filters).some(Boolean) && <button className="btn secondary mini" onClick={() => setFilters({ search: '', class: '', year: '', program: '', status: '' })}>Reset filter</button>}
            {!!selectedStudents.length && <div className="student-bulk">
                <div className="section-head"><strong>{selectedStudents.length} mahasiswa dipilih</strong><div className="student-actions"><button className="btn secondary mini" disabled={busy} onClick={() => { setSelected(filtered.map((s) => s.id)); setBulkReview(null); }}>Pilih semua {filtered.length} hasil filter</button><button className="btn secondary mini" disabled={busy} onClick={() => { setSelected([]); setBulkReview(null); }}>Batalkan pilihan</button></div></div>
                {!bulkReview ? <form onSubmit={reviewBulk}>
                    <div className="student-bulk-fields"><div className="field"><label className="check-row"><input type="checkbox" checked={bulk.useClass} onChange={(e) => setBulk({ ...bulk, useClass: e.target.checked })} /> Ubah kelas / prodi</label><input aria-label="Kelas tujuan" disabled={!bulk.useClass || busy} list="student-class-options" value={bulk.class_name} onChange={(e) => setBulk({ ...bulk, class_name: e.target.value })} maxLength={100} placeholder="Kosongkan untuk melepas kelas" /></div><div className="field"><label className="check-row"><input type="checkbox" checked={bulk.useYear} onChange={(e) => setBulk({ ...bulk, useYear: e.target.checked })} /> Ubah angkatan</label><input aria-label="Angkatan tujuan" type="text" pattern="[0-9]{4}(/[0-9]{4})?" maxLength={9} disabled={!bulk.useYear || busy} value={bulk.admission_year} onChange={(e) => setBulk({ ...bulk, admission_year: e.target.value })} placeholder="Kosongkan untuk menghapus angkatan" /></div></div>
                    <button className="btn primary" disabled={busy || (!bulk.useClass && !bulk.useYear)}>Tinjau perubahan</button>
                </form> : <div role="region" aria-label="Ringkasan perubahan massal"><p><strong>{bulkReview.ids.length} mahasiswa akan diperbarui.</strong></p>{'class_name' in bulkReview.changes && <p>Kelas tujuan: <strong>{bulkReview.changes.class_name || 'Belum memiliki kelas'}</strong></p>}{'admission_year' in bulkReview.changes && <p>Angkatan tujuan: <strong>{academicYearLabel(bulkReview.changes.admission_year)}</strong></p>}<p>{bulkReview.names.slice(0, 5).join(', ')}{bulkReview.names.length > 5 ? `, dan ${bulkReview.names.length - 5} mahasiswa lainnya` : ''}.</p><p className="muted">Kelas menentukan akses mata kuliah. Password dan riwayat ujian tetap tersimpan.</p><div className="student-actions"><button className="btn primary" disabled={busy} onClick={applyBulk}>Terapkan ke {bulkReview.ids.length} mahasiswa</button><button className="btn secondary" disabled={busy} onClick={() => setBulkReview(null)}>Kembali</button></div></div>}
            </div>}
            <div className="table-wrap"><table><thead><tr><th><input type="checkbox" aria-label="Pilih mahasiswa pada halaman ini" disabled={!paged.length || busy} checked={allPageSelected} onChange={(e) => { setSelected(e.target.checked ? [...new Set([...selected, ...paged.map((s) => s.id)])] : selected.filter((id) => !paged.some((s) => s.id === id))); setBulkReview(null); }} /></th><th>NRP</th><th>Nama / email</th><th>Kelas</th><th>Angkatan</th><th>Status login</th><th>Ujian</th><th>Aksi</th></tr></thead><tbody>
                {paged.map((student) => <tr key={student.id} className={selected.includes(student.id) ? 'active' : ''}><td><input type="checkbox" aria-label={`Pilih ${student.name}`} disabled={busy} checked={selected.includes(student.id)} onChange={(e) => { setSelected(e.target.checked ? [...selected, student.id] : selected.filter((id) => id !== student.id)); setBulkReview(null); }} /></td><td>{student.nrp || '—'}</td><td><strong>{student.name}</strong>{student.email && <div className="muted student-email">{student.email}</div>}</td><td>{student.class_name || <span className="student-field-error">Belum diisi</span>}</td><td>{student.admission_year_label || academicYearLabel(student.admission_year)}</td><td><span className={`status-pill mini ${student.has_logged_in ? 'open' : 'closed'}`}>{student.has_logged_in ? 'Sudah login' : 'Belum login'}</span></td><td>{student.attempts_count}</td><td><div className="student-actions"><button className="btn secondary mini" disabled={busy} onClick={() => startEdit(student)}><Pencil size={15} /> Edit</button><button className="btn danger mini" disabled={busy || student.attempts_count > 0} title={student.attempts_count > 0 ? 'Riwayat ujian harus tetap tersimpan; akun ini tidak dapat dihapus.' : 'Hapus akun tanpa riwayat ujian'} onClick={() => deleteStudent(student)}><Trash2 size={15} /> Hapus</button></div></td></tr>)}
                {loaded && !paged.length && <tr><td colSpan="8">Tidak ada mahasiswa yang sesuai filter.</td></tr>}
            </tbody></table></div>
            <div className="student-pagination"><label>Tampilkan <select aria-label="Jumlah mahasiswa per halaman" value={pageSize} onChange={(e) => setPageSize(Number(e.target.value))}>{[20,50,100].map((size) => <option key={size}>{size}</option>)}</select> per halaman</label><span>Halaman {currentPage} / {pages}</span><button className="btn secondary mini" disabled={currentPage <= 1} onClick={() => setPage(currentPage - 1)}><ChevronLeft size={15} /> Sebelumnya</button><button className="btn secondary mini" disabled={currentPage >= pages} onClick={() => setPage(currentPage + 1)}>Berikutnya <ChevronRight size={15} /></button></div>
        </section>
    </div>;
}
