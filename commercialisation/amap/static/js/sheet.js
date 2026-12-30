class AmapSheet {

	/**
	 * Garde les personnes dont le nom contient chaque mot tapé, sans compter l'ordre, la casse ni les accents. La feuille
	 * entière est dans la page : la recherche ne demande rien au serveur, et un geste, qui ne réécrit que ses cellules, la garde.
	 */
	static search(field) {

		const words = this.normalize(field.value).split(/\s+/);
		const members = field.firstParent('.amap-sheet-members');

		let count = 0;

		members.qsa('.amap-sheet-member', member => {

			const name = this.normalize(member.qs('.amap-sheet-person').textContent);
			const match = words.every(word => name.includes(word));

			member.classList.toggle('hide', match === false);

			if(match) {
				count++;
			}

		});

		members.qs('.amap-sheet').classList.toggle('hide', count === 0);
		members.qs('.amap-sheet-none').classList.toggle('hide', count > 0);

	}

	static normalize(value) {
		return value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
	}

}
