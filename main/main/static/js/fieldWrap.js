/**
 * Une valeur d'une ligne, un nom ou un objectif, qui passe à la ligne dans son champ
 * (`\main\DesignUi::getFieldWrap()`, `util-field-wrap`). La hauteur suit le texte par `field-sizing`
 * (component.css), que ce script remplace sous un navigateur qui l'ignore.
 */
class MainFieldWrap {

	/**
	 * La valeur tient sur une ligne : Entrée ne la coupe pas. Pendant une composition, elle valide la
	 * saisie du clavier et reste au navigateur.
	 */
	static keydown(event) {

		if(event.key === 'Enter' && event.isComposing === false) {
			event.preventDefault();
		}

	}

	/**
	 * Un retour à la ligne collé, ou venu d'un clavier de téléphone qu'Entrée n'arrête pas, devient une
	 * espace, le curseur à sa place. La valeur n'est récrite que pour lui, ce qui laisse entière une
	 * composition en cours.
	 */
	static input(textarea) {

		if(/[\r\n]/.test(textarea.value)) {

			const join = value => value.replace(/\s*[\r\n]+\s*/g, ' ');
			const cursor = join(textarea.value.substring(0, textarea.selectionStart)).length;

			textarea.value = join(textarea.value);
			textarea.setSelectionRange(cursor, cursor);

		}

		this.size(textarea);

	}

	/**
	 * La hauteur, filets compris. Tous les champs repassent en `auto`, puis toutes les hauteurs se
	 * lisent, puis toutes s'écrivent : la page ne se met en page qu'une fois, quel que soit leur nombre.
	 * Un champ sans boîte, dans un écran caché, garde `auto`.
	 */
	static size(...textareas) {

		if(CSS.supports('field-sizing', 'content')) {
			return;
		}

		textareas.forEach(textarea => textarea.style.height = 'auto');

		const heights = textareas.map(textarea => (textarea.offsetHeight === 0) ? null : textarea.scrollHeight + textarea.offsetHeight - textarea.clientHeight);

		textareas.forEach((textarea, position) => {

			if(heights[position] !== null) {
				textarea.style.height = heights[position] +'px';
			}

		});

	}

}
