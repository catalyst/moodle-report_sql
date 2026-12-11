/**
 * Confirmation modal shown before saving a query the user cannot publish.
 *
 * @module     report_sql/save_confirm
 * @copyright  2026 Catalyst IT Australia
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import ModalFactory from 'core/modal_factory';
import ModalEvents from 'core/modal_events';

/**
 * Intercept the save button and ask for confirmation before submitting.
 *
 * @param {String} buttonId id of the save submit button
 * @param {String} title modal title
 * @param {String} body modal body (HTML)
 */
export const init = (buttonId, title, body) => {
    const button = document.getElementById(buttonId);
    if (!button) {
        return;
    }
    let confirmed = false;
    button.addEventListener('click', (e) => {
        if (confirmed) {
            return;
        }
        e.preventDefault();
        ModalFactory.create({
            type: ModalFactory.types.SAVE_CANCEL,
            title,
            body,
        }).then((modal) => {
            modal.getRoot().on(ModalEvents.save, () => {
                // Submit the real click once; the flag lets this handler step aside.
                confirmed = true;
                button.click();
            });
            modal.show();
            return modal;
        });
    });
};
