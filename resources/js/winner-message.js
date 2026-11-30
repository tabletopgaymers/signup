import Quill from 'quill';
import 'quill/dist/quill.snow.css';

for (const field of document.querySelectorAll('[data-winner-message]')) {
    const input = field.querySelector('textarea');
    const label = field.querySelector('label');
    const container = document.createElement('div');
    input.after(container);

    const editor = new Quill(container, {
        theme: 'snow',
        formats: ['bold', 'italic', 'underline', 'strike', 'blockquote', 'list', 'link'],
        modules: {
            toolbar: ['bold', 'italic', 'underline', 'strike', 'blockquote', { list: 'ordered' }, { list: 'bullet' }, 'link'],
        },
    });

    // The initial value is server-sanitized HTML; the server also validates all changes on submit.
    editor.setContents(editor.clipboard.convert({ html: input.value }));
    editor.root.id = input.id + '-quill';
    editor.root.setAttribute('role', 'textbox');
    editor.root.setAttribute('aria-multiline', 'true');
    label.htmlFor = editor.root.id;
    editor.root.setAttribute('aria-labelledby', label.id);
    editor.root.setAttribute('aria-describedby', 'winner-message-codes');
    label.addEventListener('click', () => editor.focus());
    input.required = false;
    input.hidden = true;
    const sync = () => {
        input.value = editor.getSemanticHTML();
    };
    editor.on('text-change', sync);
    input.form.addEventListener('submit', sync);
}
