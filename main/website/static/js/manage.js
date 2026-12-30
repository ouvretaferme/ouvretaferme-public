class WebsiteManage {

    static changeUrlAuto(fieldAuto) {

        const fieldUrl = fieldAuto.firstParent('.webpage-write-url').qs('[name="url"]');

        if(fieldAuto.checked) {
            fieldUrl.classList.add('disabled');
            this.updateUrlAuto();
        } else {
            fieldUrl.classList.remove('disabled');
        }

    }

    static changeAddress(field) {

        const warning = field.firstParent('[data-wrapper]').qs('.website-write-address-warning');

        (field.value !== field.defaultValue) ?
            warning.classList.remove('hide') :
            warning.classList.add('hide');

    }

    static updateUrlAuto(value) {

        const fieldTitle = qs('#webpage-create [name="title"]');
        const fieldUrl = qs('#webpage-create [name="url"]');

        if(fieldUrl.classList.contains('disabled') === false) {
            return;
        }

        // Une valeur posée par le script ignore le maxlength du champ, que le schéma fixe : la coupe se fait ici,
        // au dernier tiret qui tient dans la borne pour ne pas couper un mot, à la borne si un seul mot la dépasse.
        let url = fieldTitle.value.toFqn();
        const max = fieldUrl.maxLength;

        if(url.length > max) {

            const dash = url.substring(0, max + 1).lastIndexOf('-');

            if(dash > 0) {
                url = url.substring(0, dash);
            } else {
                url = url.substring(0, max);
            }

        }

        fieldUrl.value = url;

    }
    
    // Le décalage du pointeur, en pixels, qui fait entrer l'entrée tenue dans un sous-menu ou l'en fait sortir
    static menuShift = 28;

    // L'entrée tenue par la souris ou le doigt, avec son niveau et le pointeur au départ, et la position du pointeur
    static menuDrag = null;

    static initMenuEditor() {

        const editor = qs('#website-menu-editor');

        if(editor === null || editor.dataset.ready === '1') {
            return;
        }

        editor.dataset.ready = '1';

        // Sortable tient la copie qui suit le pointeur et le défilement de la page. Il ne lit pas le décalage du
        // pointeur, dont dépend le niveau : `onMove` refuse ses insertions, et `placeMenuDrag()` pose l'entrée. Les
        // flèches haut et bas de la poignée (`dragHandle.js`) appellent `onMove` sans événement d'origine.
        // `supportPointer` : Sortable s'en passe sous Safari, dont l'iPad qui se présente comme un Mac, et y partirait
        // d'événements de souris ou de toucher, sans l'identifiant que lit `moveMenuDrag()`.
        editor.qsa('[data-menu-list]').forEach(list => new Sortable(list, {
            handle: '.util-drag-handle',
            draggable: '[data-menu]',
            ghostClass: 'util-drag-ghost',
            chosenClass: 'util-drag-chosen',
            forceFallback: true,
            fallbackOnBody: true,
            supportPointer: true,
            onChoose: e => WebsiteManage.chooseMenuDrag(e),
            onStart: e => WebsiteManage.startMenuDrag(e),
            onMove: (e, originalEvent) => originalEvent === undefined,
            onEnd: e => {

                WebsiteManage.endMenuDrag(e);

                // La page a pu être quittée pendant le geste. Une erreur ici laisserait Sortable, commun à toutes les
                // listes, croire le geste en cours
                if(e.item.isConnected) {
                    WebsiteManage.changeMenu();
                }

            }
        }));

        WebsiteManage.refreshMenus();

    }

    static getMenuEntry(item) {
        return item.querySelector(':scope > .util-deck');
    }

    static getMenuList(item) {
        return item.querySelector(':scope > .util-deck-branch > [data-menu-list]');
    }

    static isMenuChild(item) {
        return item.parentElement.closest('[data-menu]') !== null;
    }

    static isMenuParent(item) {
        return WebsiteManage.getMenuList(item).childElementCount > 0;
    }

    // L'entrée du premier niveau qui porte celle-ci, ou elle-même
    static getMenuRoot(item) {
        return item.parentElement.closest('[data-menu]') ?? item;
    }

    // Le doigt qui prend la poignée mène le geste : un second peut le faire partir avant lui
    static chooseMenuDrag(e) {

        const {pointerId, clientX, clientY} = e.originalEvent;

        WebsiteManage.menuDrag = {
            item: e.item,
            pointer: pointerId,
            isChild: WebsiteManage.isMenuChild(e.item),
            startX: clientX,
            x: clientX,
            y: clientY
        };

    }

    static startMenuDrag(e) {

        // Les flèches de la poignée déplacent l'entrée sans pointeur à suivre
        if(e.originalEvent === undefined) {
            return;
        }

        // La copie est posée dans `body`, hors de la liste qui fait de l'entrée une ligne au téléphone
        Sortable.ghost.classList.add('util-deck-rows-sm-down');

        // Sortable avale le clic qui suit le lâcher tant qu'il n'a vu que l'entrée tenue sous le pointeur, où
        // `placeMenuDrag()` la garde : il voit la liste à travers elle, et le premier toucher d'après n'est pas perdu
        e.item.style.pointerEvents = 'none';

        document.addEventListener('pointermove', WebsiteManage.moveMenuDrag);
        // Au bord de l'écran, la page défile sous un pointeur immobile
        window.addEventListener('scroll', WebsiteManage.placeMenuDrag, true);

    }

    static moveMenuDrag(e) {

        if(WebsiteManage.menuDrag.pointer !== e.pointerId) {
            return;
        }

        WebsiteManage.menuDrag.x = e.clientX;
        WebsiteManage.menuDrag.y = e.clientY;

        WebsiteManage.placeMenuDrag();

    }

    static endMenuDrag(e) {

        if(e.originalEvent === undefined) {
            return;
        }

        e.item.style.removeProperty('pointer-events');

        document.removeEventListener('pointermove', WebsiteManage.moveMenuDrag);
        window.removeEventListener('scroll', WebsiteManage.placeMenuDrag, true);

        // Sortable annonce le début du geste après coup : un geste bref peut finir sans qu'aucun mouvement ait été lu
        if(e.originalEvent?.type === 'pointerup') {
            WebsiteManage.moveMenuDrag(e.originalEvent);
        }

        WebsiteManage.menuDrag = null;
        WebsiteManage.selectMenu(null);

    }

    /**
     * La hauteur du pointeur donne le rang de l'entrée tenue, et son décalage son niveau. Une entrée qui porte un
     * sous-menu reste au premier niveau et passe les autres avec le leur. Celle qui n'a rien au-dessus d'elle y reste
     * aussi, et celle qui se pose entre deux entrées d'un sous-menu en fait partie.
     */
    static placeMenuDrag() {

        const {item, isChild, startX, x, y} = WebsiteManage.menuDrag;

        if(item.isConnected === false) {
            return;
        }

        const top = qs('#website-menu-editor > [data-menu-list]');
        const isParent = WebsiteManage.isMenuParent(item);

        const others = Array.from(isParent ? top.children : top.querySelectorAll('[data-menu]')).filter(other => other !== item);
        const middles = others.map(other => {
            const box = (isParent ? other : WebsiteManage.getMenuEntry(other)).getBoundingClientRect();
            return (box.top + box.bottom) / 2;
        });

        let rank = others.filter(other => (other.compareDocumentPosition(item) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0).length;

        if(rank > 0 && y < middles[rank - 1]) {
            while(rank > 0 && y < middles[rank - 1]) {
                rank--;
            }
        } else {
            while(rank < others.length && y > middles[rank]) {
                rank++;
            }
        }

        const previous = others[rank - 1] ?? null;
        const next = others[rank] ?? null;
        const parent = (previous === null) ? null : WebsiteManage.getMenuRoot(previous);
        const shift = x - startX;

        let nested = isChild;

        if(isParent || previous === null) {
            nested = false;
        } else if(next !== null && WebsiteManage.isMenuChild(next)) {
            nested = true;
        } else if(Math.abs(shift) > WebsiteManage.menuShift) {
            nested = (shift > 0);
        }

        const list = nested ? WebsiteManage.getMenuList(parent) : top;
        const after = (nested && previous !== parent) ? previous : (nested ? null : parent);
        const before = (after === null) ? list.firstElementChild : after.nextElementSibling;

        if(
            item.parentElement !== list ||
            (before !== item && before !== item.nextElementSibling)
        ) {
            list.insertBefore(item, before);
        }

        WebsiteManage.selectMenu(nested ? parent : null);

    }

    // L'entrée dont le sous-menu reçoit celle qu'on tient
    static selectMenu(item) {

        qsa('#website-menu-editor [data-menu]').forEach(other => {
            WebsiteManage.getMenuEntry(other).classList.toggle('util-deck-selected', other === item);
        });

    }

    static nestMenu(item, parent) {
        WebsiteManage.getMenuList(parent).append(item);
        WebsiteManage.changeMenu();
    }

    static leaveMenu(item) {
        WebsiteManage.getMenuRoot(item).after(item);
        WebsiteManage.changeMenu();
    }

    // Les flèches droite et gauche de la poignée font ce que fait le décalage du pointeur
    static shiftMenu(handle, nested) {

        const item = handle.closest('[data-menu]');
        const previous = item.previousElementSibling;

        // Une seconde flèche dans le même sens ne fait rien
        if(WebsiteManage.isMenuChild(item) === nested) {
            return;
        }

        if(nested === false) {
            WebsiteManage.leaveMenu(item);
        } else if(previous !== null && WebsiteManage.isMenuParent(item) === false) {
            WebsiteManage.nestMenu(item, previous);
        }

        // Retiré du document le temps du déplacement, l'élément a perdu le focus
        handle.focus();

    }

    static changeMenu() {
        WebsiteManage.refreshMenus();
        WebsiteManage.saveMenuOrder();
    }

    static refreshMenus() {
        qsa('#website-menu-editor [data-menu]').forEach(item => WebsiteManage.refreshMenu(item, WebsiteManage.getMenuEntry(item)));
    }

    // Les gestes d'une entrée et la question de son retrait suivent sa place. `node` est sa ligne, ou son menu ouvert,
    // que `Lime.Dropdown` a sorti d'elle.
    static refreshMenu(item, node) {

        const isChild = WebsiteManage.isMenuChild(item);
        const isParent = WebsiteManage.isMenuParent(item);

        node.qsa('[data-menu-root]', element => element.classList.toggle('hide', isChild));
        node.qsa('[data-menu-leave]', element => element.classList.toggle('hide', isChild === false));
        node.qsa('[data-menu-single]', element => element.classList.toggle('hide', isParent));
        node.qsa('[data-menu-parent]', element => element.classList.toggle('hide', isParent === false));
        node.qsa('[data-menu-confirm-single]', element => {
            element.dataset.confirm = isParent ? element.dataset.menuConfirmParent : element.dataset.menuConfirmSingle;
        });

    }

    static fillMenu(item, list) {

        WebsiteManage.refreshMenu(item, list);

        list.qsa('.dropdown-item-group-open', group => group.classList.remove('dropdown-item-group-open'));

        list.qs('[data-menu-places]', group => {

            const root = WebsiteManage.getMenuRoot(item);
            const parents = WebsiteManage.isMenuParent(item) ?
                [] :
                Array.from(qs('#website-menu-editor > [data-menu-list]').children).filter(parent => parent !== root);

            const places = parents.map(parent => {

                const place = document.createElement('a');

                place.className = 'dropdown-item';
                place.dataset.menuNest = parent.dataset.menu;
                place.textContent = parent.dataset.menuName;

                return place;

            });

            group.nextElementSibling.replaceChildren(...places);
            group.nextElementSibling.classList.toggle('hide', places.length === 0);
            group.classList.toggle('hide', places.length === 0);

        });

    }

    static saveMenuOrder() {

        const editor = qs('#website-menu-editor');
        const positions = Array.from(editor.querySelectorAll('[data-menu]'), item => {

            const parent = item.parentElement.closest('[data-menu]');

            return {
                id: parseInt(item.dataset.menu),
                parent: parent === null ? null : parseInt(parent.dataset.menu)
            };

        });

        new Ajax.Query()
            .url('/website/menu:doUpdatePositions')
            .body({
                structure: editor.dataset.structure,
                id: editor.dataset.website,
                positions: JSON.stringify(positions)
            })
            .fetch();

    }

}

document.delegateEventListener('input', '#webpage-create [name="title"]', () => {

    WebsiteManage.updateUrlAuto();

});

document.addEventListener('navigation.wakeup', () => WebsiteManage.initMenuEditor());

// Avant l'affichage : `Lime.Dropdown` place le menu d'après sa hauteur
document.addEventListener('dropdownBeforeShow', e => {

    const item = e.detail.button.closest('#website-menu-editor [data-menu]');

    if(item !== null) {
        WebsiteManage.fillMenu(item, e.detail.list);
    }

}, true);

document.delegateEventListener('click', '[data-menu-nest]', function() {

    const item = this.closest('.dropdown-list').button.closest('[data-menu]');

    WebsiteManage.nestMenu(item, qs('#website-menu-editor [data-menu="'+ this.dataset.menuNest +'"]'));

});

document.delegateEventListener('click', '[data-menu-leave]', function() {

    WebsiteManage.leaveMenu(this.closest('.dropdown-list').button.closest('[data-menu]'));

});

// Une flèche avec une touche de modification reste au navigateur et au lecteur d'écran
document.delegateEventListener('keydown', '#website-menu-editor .util-drag-handle', function(e) {

    if(
        (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') ||
        e.altKey || e.ctrlKey || e.metaKey || e.shiftKey
    ) {
        return;
    }

    e.preventDefault();

    WebsiteManage.shiftMenu(this, e.key === 'ArrowRight');

});
