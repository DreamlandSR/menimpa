/** Isi lang/id/terms.php setelah placeholder diganti (props halaman Terms). */
export interface TermsSection {
    id: string;
    heading: string;
    paragraphs?: string[];
    items?: string[];
}

export interface TermsContent {
    updated: string;
    title: string;
    summary: { heading: string; intro: string; points: string[]; read_more: string };
    sections: TermsSection[];
    form: {
        heading: string;
        checkbox: string;
        submit: string;
        submitting: string;
        must_check: string;
        reaccept: string;
        failed: string;
    };
    accepted: string;
    back_home: string;
}
