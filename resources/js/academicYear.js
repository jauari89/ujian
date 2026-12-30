export function academicYearLabel(value, fallback = 'Belum diisi') {
    if (value == null || value === '') return fallback;
    const text = String(value).trim();
    if (/^\d{4}$/.test(text)) return `${text}/${Number(text) + 1}`;
    return text;
}
