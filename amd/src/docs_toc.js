/**
 * Float the documentation contents list in the left margin only when the page has room for it.
 *
 * Without JavaScript, or when there is no room, the contents list stays inline above the content.
 *
 * @module     report_sql/docs_toc
 * @copyright  2026 Catalyst IT Australia
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const FLOATING_CLASS = 'rs-docs-floating';

/**
 * Watch the space left of the content and switch between the floating and inline contents list.
 */
export const init = () => {
    const wrapper = document.querySelector('[data-region="rs-docs"]');
    const toc = wrapper?.querySelector('.rs-docs-toc');
    if (!toc) {
        return;
    }

    const update = () => {
        // Anything left of #page, such as an open drawer, is not available to float into.
        const boundary = document.getElementById('page')?.getBoundingClientRect().left ?? 0;
        const gap = parseFloat(getComputedStyle(toc).marginRight) || 0;
        const needed = parseFloat(getComputedStyle(toc).width) + gap;
        const available = wrapper.getBoundingClientRect().left - boundary;
        wrapper.classList.toggle(FLOATING_CLASS, available >= needed);
    };

    update();
    const observer = new ResizeObserver(update);
    observer.observe(wrapper);
    observer.observe(document.body);
    window.addEventListener('resize', update);
};
