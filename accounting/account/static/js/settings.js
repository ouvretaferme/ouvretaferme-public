class AccountSettings {

	static scrolls = {};

	// Lime.History ne note que le défilement de la fenêtre et Lime.Scroll que le défilement horizontal :
	// celui du cadre se note ici, au clic qui ouvre le panneau, pour que le plan rechargé le retrouve
	static keepScroll(frame) {

		const url = location.href;

		if(this.scrolls[url] !== undefined) {
			frame.scrollTop = this.scrolls[url];
		}

		const save = () => this.scrolls[url] = frame.scrollTop;

		frame.addEventListener('scroll', save, {passive: true});
		frame.addEventListener('pointerdown', save, {passive: true});

	}

	static scrollTo(target) {

		const row = qs('tr[name="account-'+ CSS.escape(target.dataset.account) +'"]');

		// Une recherche a pu ôter le compte de TVA de la liste
		if(row === null) {
			return;
		}

		const { top: mainTop} = qs('main').getBoundingClientRect();
		const { top: trTop} = row.getBoundingClientRect();
		const stickyHeight = qs('#account-list .thead-sticky').scrollHeight;
		const frame = qs('#account-list').firstParent('.util-overflow-frame');

		if(frame.scrollHeight > frame.clientHeight) {

			const { top: frameTop } = frame.getBoundingClientRect();

			window.scrollTo({top: frameTop - mainTop, behavior: 'smooth'});
			frame.scrollTo({top: trTop - frameTop + frame.scrollTop - stickyHeight, behavior: 'smooth'});

		} else {
			window.scrollTo({top: trTop - mainTop - stickyHeight, behavior: 'smooth'});
		}

		qs('#account-list tr.row-highlight')?.classList.remove('row-highlight');
		row.classList.add('row-highlight');

	}

	static toggleSelection(target) {

		CheckboxField.all(target.firstParent('table'), target.checked, '[name^="batch[]"]');

		this.changeSelection(target);

	}

	static changeSelection(target) {

		return Batch.changeSelection('#batch-journal', null, function(selection) {

			let ids = '';
			let idsList = [];

			selection.forEach(node => {


				ids += '&ids[]='+ node.value;
				idsList[idsList.length] = node.value;

			});

			return 1;

		});

	}

}
