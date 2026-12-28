import Quill from 'quill';
import 'quill/dist/quill.snow.css';

// Name => tooltip. The names must match $rich-text-colors in assets/scss/_colors.scss and RichTextSanitizer::TEXT_COLORS.
// No hyphens: Quill takes everything after the last one in `ql-color-<name>` for the value.
const TEXT_COLORS = {
    black100: 'Černá',
    black90: 'Černá 90 %',
    black80: 'Černá 80 %',
    black70: 'Černá 70 %',
    violet: 'Fialová',
    raspberry: 'Malinová',
    terracotta: 'Terakota',
    olive: 'Olivová',
    teal: 'Petrolejová',
};

// Colors as classes, not inline styles; the whitelist also drops any other color pasted from Word or a website.
const ColorClass = Quill.import('attributors/class/color');
ColorClass.whitelist = Object.keys(TEXT_COLORS);
Quill.register(ColorClass, true);

function labelColorPicker(toolbar) {
    const picker = toolbar.querySelector('.ql-picker.ql-color');
    picker.title = 'Barva textu';
    picker.querySelectorAll('.ql-picker-item').forEach((item) => {
        const label = TEXT_COLORS[item.dataset.value] ?? 'Výchozí barva';
        item.title = label;
        item.setAttribute('aria-label', label);
    });
}

export function initRichText(scope = document) {
    scope.querySelectorAll('textarea[data-richtext]').forEach((textarea) => {
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'btn btn-sm btn-link text-decoration-none px-0 mb-1 d-block';
        toggle.innerHTML = '<i class="bi bi-code-slash me-1"></i>Zdrojový kód';

        const editorContainer = document.createElement('div');

        textarea.insertAdjacentElement('afterend', editorContainer);
        textarea.insertAdjacentElement('afterend', toggle);
        textarea.hidden = true;

        const quill = new Quill(editorContainer, {
            theme: 'snow', placeholder: textarea.placeholder, modules: {
                // what this produces must stay in the allowlist of App\Helpers\RichTextSanitizer
                toolbar: [[{header: [2, 3, 4, 5, false]}], ['bold', 'italic', 'underline', 'strike'], [{color: [false, ...Object.keys(TEXT_COLORS)]}], ['link'], [{list: 'ordered'}, {list: 'bullet'}], [{align: []}], ['blockquote'], ['clean'],],
            }, formats: ['header', 'align', 'bold', 'italic', 'underline', 'strike', 'color', 'link', 'list', 'blockquote'],
        });
        labelColorPicker(quill.getModule('toolbar').container);
        quill.clipboard.dangerouslyPasteHTML(textarea.value);

        let sourceMode = false;
        toggle.addEventListener('click', () => {
            sourceMode = !sourceMode;

            if (sourceMode) {
                textarea.value = quill.root.innerHTML;
                textarea.hidden = false;
                editorContainer.hidden = true;
                toggle.innerHTML = '<i class="bi bi-eye me-1"></i>Náhled';
            } else {
                quill.setText('');
                quill.clipboard.dangerouslyPasteHTML(textarea.value);
                textarea.hidden = true;
                editorContainer.hidden = false;
                toggle.innerHTML = '<i class="bi bi-code-slash me-1"></i>Zdrojový kód';
            }
        });

        textarea.form?.addEventListener('submit', () => {
            if (!sourceMode) {
                textarea.value = quill.root.innerHTML;
            }
        });
    });
}
