/** Isi placeholder gaya Laravel (`:nama`) di teks dari lang/id/*.php. */
export function fill(template: string, values: Record<string, string | number>): string {
    return template.replace(/:([a-z_]+)/g, (match, key: string) => (key in values ? String(values[key]) : match));
}

/** Ukuran berkas, format Indonesia (sama dengan App\Support\Bytes::human). */
export function formatBytes(bytes: number): string {
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let i = 0;
    while (value >= 1024 && i < units.length - 1) {
        value /= 1024;
        i++;
    }
    if (i === 0) {
        return `${bytes} B`;
    }
    return `${value.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} ${units[i]}`;
}

export interface RemainingStrings {
    label: string;
    soon: string;
    saved: string;
    hours: string;
    minutes: string;
}

/** "Dihapus otomatis dalam 23 jam 5 menit"; dibulatkan ke atas per menit agar tidak pernah melebih-lebihkan sisa. */
export function formatRemaining(expiresAt: string | null, now: Date, strings: RemainingStrings): string {
    if (expiresAt === null) {
        return strings.saved;
    }
    const minutes = Math.ceil((new Date(expiresAt).getTime() - now.getTime()) / 60_000);
    if (minutes <= 1) {
        return strings.soon;
    }
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    const parts = [
        h > 0 ? fill(strings.hours, { count: h }) : null,
        m > 0 ? fill(strings.minutes, { count: m }) : null,
    ].filter(Boolean);
    return fill(strings.label, { time: parts.join(' ') });
}

export function formatDate(iso: string): string {
    return new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso));
}

/** Jam:menit:detik (zona waktu peramban), mis. untuk "Diperiksa pukul 14.03.21". */
export function formatTime(iso: string): string {
    return new Intl.DateTimeFormat('id-ID', { timeStyle: 'medium' }).format(new Date(iso));
}
