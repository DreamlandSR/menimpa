import { describe, expect, it } from 'vitest';
import { projectStrings } from '@/components/__tests__/fixtures';
import { fill, formatBytes, formatRemaining } from '../format';

const now = new Date('2026-12-12T10:00:00Z');
const at = (minutes: number) => new Date(now.getTime() + minutes * 60_000).toISOString();

describe('formatRemaining', () => {
    it('menampilkan jam dan menit, dibulatkan ke atas per menit', () => {
        expect(formatRemaining(at(23 * 60 + 5), now, projectStrings.remaining)).toBe(
            'Dihapus otomatis dalam 23 jam 5 menit',
        );
        expect(formatRemaining(at(120), now, projectStrings.remaining)).toBe('Dihapus otomatis dalam 2 jam');
        expect(formatRemaining(at(4.2), now, projectStrings.remaining)).toBe('Dihapus otomatis dalam 5 menit');
    });

    it('menangani waktu hampir habis, lewat, dan proyek tersimpan', () => {
        expect(formatRemaining(at(0.5), now, projectStrings.remaining)).toBe(projectStrings.remaining.soon);
        expect(formatRemaining(at(-10), now, projectStrings.remaining)).toBe(projectStrings.remaining.soon);
        expect(formatRemaining(null, now, projectStrings.remaining)).toBe(projectStrings.remaining.saved);
    });
});

describe('formatBytes', () => {
    it('memakai satuan dan koma desimal Indonesia', () => {
        expect(formatBytes(512)).toBe('512 B');
        expect(formatBytes(1536)).toBe('1,5 KB');
        expect(formatBytes(4.2 * 1024 * 1024)).toBe('4,2 MB');
    });
});

describe('fill', () => {
    it('mengisi placeholder dan membiarkan yang tidak dikenal', () => {
        expect(fill(':a dan :b, :c', { a: 1, b: 'dua' })).toBe('1 dan dua, :c');
    });
});
