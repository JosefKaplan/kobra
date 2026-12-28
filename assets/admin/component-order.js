import Sortable from 'sortablejs';

const card = (item) => document.getElementById(`component-${item.dataset.id}`);

async function saveOrder(endpoint, ids) {
    const body = new FormData();
    ids.forEach((id) => body.append('ids[]', id));
    let data;
    try {
        data = await (await fetch(endpoint, {method: 'POST', body})).json();
    } catch {
        throw new Error('Pořadí se nepodařilo uložit. Obnovte stránku a zkuste to znovu.');
    }
    if (data.error) throw new Error(data.error);
}

// the editing cards follow the list: moved in place, so unsaved text in their forms survives
function syncCard(item) {
    const {previousElementSibling: previous, nextElementSibling: next} = item;
    if (next) card(next).before(card(item)); else card(previous).after(card(item));
}

function renumberCards(items) {
    items.forEach((item, index) => {
        const el = card(item);
        el.querySelector('[data-counter]').textContent = `#${index + 1}`;
        el.querySelector('[data-move="up"]').classList.toggle('disabled', index === 0);
        el.querySelector('[data-move="down"]').classList.toggle('disabled', index === items.length - 1);
    });
}

// see the componentOrder define in Admin/Page/_componentEditor.latte
function initOrder(root) {
    const list = root.querySelector('[data-order-items]');
    const status = root.querySelector('[data-order-status]');
    let savedOrder;

    const showStatus = (text, failed = false) => {
        status.textContent = text;
        status.classList.toggle('text-danger', failed);
        status.classList.toggle('text-muted', !failed);
    };
    const applyToCards = (item) => {
        syncCard(item);
        renumberCards([...list.children]);
    };

    const sortable = Sortable.create(list, {
        dataIdAttr: 'data-id',
        animation: 150,
        // the library's own dragging instead of the browser's, which behaves differently in every browser
        forceFallback: true,
        fallbackOnBody: true,
        fallbackTolerance: 4, // a shorter move is a click: jump to the block
        delay: 150, // on touch screens a swipe scrolls, holding drags
        delayOnTouchOnly: true,
        ghostClass: 'component-order-placeholder',
        onEnd: async ({item, oldIndex, newIndex}) => {
            if (oldIndex === newIndex) return;
            applyToCards(item);
            // one save at a time, so an older order can't overwrite a newer one
            sortable.option('disabled', true);
            showStatus('Ukládám…');
            try {
                await saveOrder(root.dataset.endpoint, sortable.toArray());
                savedOrder = sortable.toArray();
                showStatus('Pořadí uloženo');
            } catch (e) {
                sortable.sort(savedOrder, true);
                applyToCards(item);
                showStatus(e.message, true);
            }
            sortable.option('disabled', false);
        },
    });
    savedOrder = sortable.toArray();
}

export function initComponentOrder() {
    document.querySelectorAll('[data-component-order]').forEach(initOrder);
}
