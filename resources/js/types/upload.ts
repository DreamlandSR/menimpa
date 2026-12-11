/** Prop `upload` halaman beranda (lang/id/upload.php + batas dari config/menimpa.php). */
export interface UploadStrings {
    heading: string;
    hint: string;
    choose: string;
    drop_here: string;
    uploading: string;
    privacy: string;
    errors: Record<UploadErrorCode, string>;
    maxBytes: number;
    mimes: string[];
}

export type UploadErrorCode =
    | 'required'
    | 'upload_failed'
    | 'file_too_large'
    | 'unsupported_format'
    | 'animated_image'
    | 'corrupt_image'
    | 'image_too_large'
    | 'too_many_files'
    | 'clipboard_empty'
    | 'vision_unavailable';

export interface CreatedProject {
    project: { id: string; width: number; height: number; expires_at: string | null; editor_url: string };
    timings: Record<string, number>;
}
