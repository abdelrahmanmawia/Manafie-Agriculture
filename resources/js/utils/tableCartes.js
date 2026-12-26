// A list table marked `table-cartes` reads as a column of cards on a phone (app.css, under
// 640px): each row a card, each cell a line with its column's name in front. The names are
// copied here from the table's header onto the cells (`data-label`), so a page only adds the
// class — no label to repeat per cell. Runs on every change of the page (rows filtered, sorted,
// paginated, a new page), only touching tables that have the class.
function etiqueter() {
    document.querySelectorAll('table.table-cartes').forEach((table) => {
        const titres = [...table.querySelectorAll('thead th')].map((th) => th.innerText.trim());
        if (titres.length === 0) return;
        table.querySelectorAll('tbody tr, tfoot tr').forEach((tr) => {
            let col = 0;
            [...tr.children].forEach((td) => {
                const titre = titres[col] || '';
                const label = td.colSpan > 1 || /^actions?$/i.test(titre) ? '' : titre;
                if (label && td.getAttribute('data-label') !== label) td.setAttribute('data-label', label);
                if (!label && td.hasAttribute('data-label')) td.removeAttribute('data-label');
                col += td.colSpan || 1;
            });
        });
    });
}

if (typeof window !== 'undefined' && typeof MutationObserver !== 'undefined') {
    let prevu = false;
    const planifier = () => {
        if (prevu) return;
        prevu = true;
        requestAnimationFrame(() => { prevu = false; etiqueter(); });
    };
    new MutationObserver(planifier).observe(document.documentElement, { childList: true, subtree: true });
    document.addEventListener('DOMContentLoaded', planifier);
}
