/* Modo Events – progressive enhancement. The calendar and lists work without JS. */
(function () {
    'use strict';

    document.documentElement.classList.add('mev-js');

    // Collapsible long descriptions -----------------------------------------------------------------
    document.querySelectorAll('[data-mev-toggle]').forEach(function (button) {
        var description = button.previousElementSibling;
        if (!description || !description.hasAttribute('data-mev-desc')) {
            return;
        }

        button.addEventListener('click', function () {
            var collapsed = description.classList.toggle('is-collapsed');
            button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            var label = collapsed ? button.getAttribute('data-mev-more') : button.getAttribute('data-mev-less');
            if (label) {
                button.textContent = label;
            }
        });
    });

    // Keyboard navigation inside the month grid -----------------------------------------------------
    document.querySelectorAll('[data-mev-calendar]').forEach(function (calendar) {
        var cells = Array.prototype.slice.call(calendar.querySelectorAll('[data-mev-day]'));
        if (!cells.length) {
            return;
        }

        var moveFocus = function (fromIndex, offset) {
            var targetIndex = fromIndex + offset;
            if (targetIndex < 0 || targetIndex >= cells.length) {
                return;
            }
            cells.forEach(function (cell) {
                cell.setAttribute('tabindex', '-1');
            });
            var target = cells[targetIndex];
            target.setAttribute('tabindex', '0');
            target.focus();
        };

        cells.forEach(function (cell, index) {
            cell.addEventListener('keydown', function (event) {
                var offset = 0;
                switch (event.key) {
                    case 'ArrowLeft':
                        offset = -1;
                        break;
                    case 'ArrowRight':
                        offset = 1;
                        break;
                    case 'ArrowUp':
                        offset = -7;
                        break;
                    case 'ArrowDown':
                        offset = 7;
                        break;
                    case 'Home':
                        moveFocus(index, -index);
                        event.preventDefault();
                        return;
                    case 'End':
                        moveFocus(index, cells.length - 1 - index);
                        event.preventDefault();
                        return;
                    default:
                        return;
                }
                event.preventDefault();
                moveFocus(index, offset);
            });
        });
    });
})();
