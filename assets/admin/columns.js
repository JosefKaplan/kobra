/**
 * Column widths panel of the columns screen (columns.latte): redraws the preview bar while the
 * selects change and offers only widths that leave room for the computed columns.
 * The shares follow App\Entity\PageComponent::getColumnShares(), which the web renders by.
 */
export function initColumnWidths() {
    document.querySelectorAll('[data-column-widths]').forEach((panel) => {
        const gridSize = Number(panel.dataset.gridSize);
        const minComputed = Number(panel.dataset.minComputed);
        const columns = [...panel.querySelectorAll('[data-column]')].map((column) => ({
            preview: column,
            percent: column.querySelector('[data-column-percent]'),
            select: column.querySelector('select'),
        }));

        const redraw = () => {
            const widths = columns.map(({select}) => Number(select.value)); // 0 = computed
            const fixedSum = widths.reduce((sum, width) => sum + width, 0);
            const computedCount = widths.filter((width) => width === 0).length;
            const computedShare = Math.max(minComputed, (gridSize - fixedSum) / (computedCount || 1));
            const total = fixedSum + computedCount * computedShare;

            columns.forEach(({preview, percent, select}, index) => {
                const share = widths[index] || computedShare;
                preview.style.flexGrow = share;
                percent.textContent = `${Math.round(share / total * 100)} %`;

                const otherFixed = fixedSum - widths[index];
                const otherComputed = computedCount - (widths[index] === 0 ? 1 : 0);
                for (const option of select.options) {
                    const width = Number(option.value);
                    option.disabled = width !== 0 && !option.selected
                        && (otherComputed === 0 || otherFixed + width + otherComputed * minComputed > gridSize);
                }
            });
        };

        panel.addEventListener('change', redraw);
        panel.querySelector('[data-columns-equal]').addEventListener('click', () => {
            columns.forEach(({select}) => { select.value = ''; });
            redraw();
        });
        redraw();
    });
}
