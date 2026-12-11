(function () {
    'use strict';
    const root = document.querySelector('.function-form-widget');
    const list = document.querySelector('.member-post-list');
    if (list) {
        const page = document.querySelector('.member-posts-page');
        const get = key => page.querySelector('[data-post-'+key+']');
        const rows = Array.from(list.children); let current = 1;
        function refresh() {
            const term = get('search').value.toLowerCase();
            const status = get('status').value;
            const size = Number(get('size').value);
            const matches = rows.filter(row => (!status || row.dataset.status === status) && row.textContent.toLowerCase().includes(term));
            matches.sort((a,b) => (Number(b.dataset.postId)-Number(a.dataset.postId))*(get('sort').value==='old'?-1:1));
            const total = Math.max(1,Math.ceil(matches.length/size)); current=Math.min(current,total);
            rows.forEach(row=>row.hidden=true);
            matches.slice((current-1)*size,current*size).forEach(row=>{list.append(row);row.hidden=false;});
            get('page-label').textContent='Showing page '+current+' of '+total;
            get('page').textContent=current; get('prev').disabled=current===1; get('next').disabled=current===total;
        }
        ['size','sort','status','search'].forEach(key=>get(key).addEventListener(key==='search'?'input':'change',()=>{current=1;refresh();}));
        get('prev').onclick=()=>{current--;refresh();}; get('next').onclick=()=>{current++;refresh();};
        rows.forEach(row=>{const menu=row.querySelector('details'); menu.addEventListener('toggle',()=>{if(menu.open) rows.forEach(other=>{if(other!==row) other.querySelector('details').open=false;});});});
        refresh();
    }
    if (!root) return;

    const form = root.querySelector('form');
    if (!form) return;

    if (window.memberPostPrefill) Array.from(form.elements).forEach(el=>{
        const match=/^fields\[([^\]]+)\]/.exec(el.name); if(!match || !(match[1] in window.memberPostPrefill) || el.type==='file') return;
        const value=String(window.memberPostPrefill[match[1]] ?? '');
        if(el.type==='radio'||el.type==='checkbox') el.checked=el.value===value || (value==='1' && /^(yes|true|publish)$/i.test(el.value)) || (value==='0' && /^no$/i.test(el.value)); else el.value=value;
    });
    const fields = Array.from(form.querySelectorAll(':scope > .public-form-field'));
    const top = document.createElement('div'); top.className='member-post-top';
    const left = document.createElement('div'); left.className='member-post-left';
    const right = document.createElement('div'); right.className='member-post-right';
    top.append(left,right);
    if (fields.length) {
        // Only group the leading fields. Once a full-width field is reached,
        // leave it and all subsequent fields in their configured DOM order.
        let leading = true;
        fields.forEach(field => {
            if (field.querySelector('textarea, input[type=date]')) leading = false;
            if (!leading) return;
            if (!top.parentNode) field.before(top);
            (field.querySelector('input[type=file]') ? right : left).append(field);
        });
        if (!right.children.length) top.classList.add('no-image');
    }
    const imageInput = form.querySelector('input[type="file"]');
    if (imageInput) {
        imageInput.accept = 'image/jpeg,image/png,image/webp,image/gif';
        const preview = document.createElement('div');
        preview.className = 'member-post-image-preview';
        preview.hidden = true;
        imageInput.insertAdjacentElement('afterend', preview);
        const placeholder = document.createElement('div');
        placeholder.className = 'member-post-image-placeholder';
        placeholder.innerHTML = '<i class="fa fa-picture-o" aria-hidden="true"></i><span>ADD AN IMAGE</span>';
        const upload = document.createElement('button');
        upload.type = 'button';
        upload.className = 'member-post-upload-button';
        upload.innerHTML = '<i class="fa fa-upload" aria-hidden="true"></i> Upload Image';
        upload.addEventListener('click', () => imageInput.click());
        imageInput.before(placeholder, upload);
        imageInput.hidden = true;
        if(window.memberPostExistingImage){imageInput.required=false; const img=document.createElement('img');img.src=window.memberPostExistingImage;preview.append(img);preview.hidden=false;placeholder.hidden=true;}
        imageInput.addEventListener('invalid', () => { imageInput.hidden = false; });

        imageInput.addEventListener('change', function () {
            preview.replaceChildren();
            placeholder.hidden = false;
            const file = imageInput.files && imageInput.files[0];
            if (!file) {
                preview.hidden = true;
                return;
            }
            if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type) || file.size > 5 * 1024 * 1024) {
                imageInput.value = '';
                preview.textContent = 'Choose a JPG, PNG, WEBP or GIF image smaller than 5 MB.';
                preview.hidden = false;
                return;
            }
            const image = document.createElement('img');
            image.alt = 'Selected article image preview';
            image.src = URL.createObjectURL(file);
            image.onload = function () { URL.revokeObjectURL(image.src); };
            preview.appendChild(image);
            placeholder.hidden = true;
            preview.hidden = false;
        });
    }

    const startEditor = function () {
        if (!window.CKEDITOR || !window.CKEDITOR.ClassicEditor) return;
        form.querySelectorAll('textarea').forEach(function (field) {
            if (field.name === 'fields[event_address]') return;
            if (field.dataset.memberEditorReady === '1') return;
            field.dataset.memberEditorReady = '1';
            window.CKEDITOR.ClassicEditor.create(field, {
                licenseKey: window.memberPostEditorLicense,
                plugins: ['Essentials','Paragraph','Heading','Bold','Italic','Underline','FontSize','FontFamily','FontColor','FontBackgroundColor','List','Link','Table','TableToolbar','BlockQuote','Alignment','Indent','IndentBlock','SourceEditing'].map(name=>window.CKEDITOR[name]).filter(plugin=>typeof plugin==='function'),
                toolbar: {
                    items: ['undo', 'redo', '|', 'bold', 'italic', 'underline', '|', 'fontSize', 'fontColor', 'fontBackgroundColor', '|', 'bulletedList', 'numberedList', '|', 'link', 'insertTable', 'blockQuote', '|', 'alignment', 'outdent', 'indent', '|', 'sourceEditing'],
                    shouldNotGroupWhenFull: true
                },
                placeholder: field.getAttribute('placeholder') || 'Type Something'
            }).then(function (editor) {
                const required = field.required; field.required=false;
                const counter=document.createElement('div'); counter.className='member-post-counter';
                editor.ui.view.element.after(counter);
                function sync(){field.value=editor.getData(); const doc=new DOMParser().parseFromString(field.value,'text/html'); counter.textContent='Characters: '+(doc.body.textContent||'').length;}
                editor.model.document.on('change:data',sync); sync();
                form.addEventListener('submit', function (event) {sync(); if(required && !new DOMParser().parseFromString(field.value,'text/html').body.textContent.trim()){event.preventDefault();editor.editing.view.focus();counter.textContent='Please complete this field.';}});
            }).catch(function (error) {
                console.error('Post CKEditor initialization failed',error);
                field.dataset.memberEditorReady = '0';
                field.insertAdjacentText('beforebegin','Rich-text editor unavailable. You can still enter text.');
            });
        });
    };

    if (window.CKEDITOR && window.CKEDITOR.ClassicEditor) {
        startEditor();
    } else {
        const script = document.createElement('script');
        script.src = 'https://cdn.ckeditor.com/ckeditor5/48.5.1/ckeditor5.umd.js';
        script.onload = startEditor; script.onerror=()=>{console.error('CKEditor CDN unavailable');};
        document.head.appendChild(script);
    }
})();
