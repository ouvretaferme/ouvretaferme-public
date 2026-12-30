<?php
namespace main;

/**
 * La valeur d'une ligne qui passe à la ligne dans son champ (`\main\DesignUi::getFieldWrap()`, `fieldWrap.js`) :
 * Entrée n'y ajoute pas de ligne, un retour collé devient une espace sans déplacer le curseur, et la hauteur suit le
 * texte, filets compris, sous un navigateur sans `field-sizing`. L'écran qui pose ses propres gestes les garde, et
 * l'objectif repris d'une proposition (`LearningObjective.take()`) prend la hauteur de sa phrase.
 *
 * `fieldWrap.js` et `learning.js` tournent dans node, chargés tels quels, sur des champs simulés : un champ d'une
 * ligne mesure 22 px, filets compris, et son contenu en demande 60. Comme dans un navigateur, écrire sa valeur porte
 * le curseur à la fin, et un champ resté à sa hauteur d'avant ne rend pas celle de son contenu. Ce que le test ne voit
 * pas : la mise en page d'un navigateur et le rendu du cadre d'un champ refusé.
 *
 * Lancement : dev/test package=main file=FieldWrap
 */
class FieldWrapTest extends \Test {

	public function testKeys(): void {

		$results = $this->play()['keys'] ?? [];

		if($results === []) {
			return;
		}

		$this->assertEquals([
			'entrée' => TRUE,
			'entrée qui valide une composition' => FALSE,
			'une lettre' => FALSE,
			'la tabulation' => FALSE,
		], $results, 'la touche retenue');

	}

	public function testPaste(): void {

		$results = $this->play()['paste'] ?? [];

		if($results === []) {
			return;
		}

		// cas => [valeur, curseur, écritures de la valeur]
		$this->assertEquals([
			'au début' => [' Semer sous abri', 1, 1],
			'au milieu' => ['Semer sous abri', 6, 1],
			'à la fin' => ['Semer sous abri ', 16, 1],
			'un retour de Windows' => ['Semer sous abri', 11, 1],
			'un retour seul d\'un ancien Mac' => ['Semer sous abri', 6, 1],
			'plusieurs lignes et leurs blancs' => ['Semer sous abri froid', 11, 1],
			'sans retour' => ['Semer  sous abri ', 3, 0],
		], $results, 'la valeur, le curseur et le nombre de fois où la valeur est récrite');

	}

	public function testSize(): void {

		$results = $this->play()['size'] ?? [];

		if($results === []) {
			return;
		}

		$this->assertEquals('62px', $results['un champ'] ?? NULL, 'le contenu et les deux filets');
		$this->assertEquals('62px', $results['un champ resté plus haut'] ?? NULL, 'le champ revient à la hauteur de ce qu\'il porte');
		$this->assertEquals('auto', $results['un champ caché'] ?? NULL, 'un champ sans boîte garde sa hauteur automatique');
		$this->assertEquals('', $results['sous field-sizing'] ?? NULL, 'la feuille de style tient la hauteur, rien ne s\'écrit');
		$this->assertEquals(['62px', '82px', '42px'], $results['trois champs'] ?? NULL, 'chacun sa hauteur');
		$this->assertEquals(['auto', 'auto', 'auto', 'read', 'read', 'read', 'write', 'write', 'write'], $results['ordre'] ?? NULL, 'tout en auto, puis tout lu, puis tout écrit');
		$this->assertEquals('62px', $results['à la frappe'] ?? NULL, 'la hauteur suit la saisie');

	}

	/** L'objectif repris d'une proposition prend la hauteur de sa phrase, sans attendre une frappe. */
	public function testObjectiveTaken(): void {

		$results = $this->play()['take'] ?? [];

		if($results === []) {
			return;
		}

		$this->assertEquals(['value' => 'Conduire une pépinière sous abri froid', 'height' => '62px'], $results, 'la phrase et la hauteur de son champ');

	}

	public function testAttributes(): void {

		$attributes = DesignUi::getFieldWrap();

		$this->assertEquals(['util-field-wrap'], preg_split('/ +/', $attributes['class'], flags: PREG_SPLIT_NO_EMPTY), 'la classe du socle');
		$this->assertEquals(1, $attributes['rows'], 'une ligne au repos');
		$this->assertEquals('MainFieldWrap.keydown(event)', $attributes['onkeydown'], 'Entrée');
		$this->assertEquals('MainFieldWrap.input(this)', $attributes['oninput'], 'la saisie');
		$this->assertEquals('MainFieldWrap.size(this)', $attributes['onrender'], 'le rendu');

		$attributes = DesignUi::getFieldWrap([
			'id' => 'field-wrap',
			'class' => 'screen-field',
			'maxlength' => 40,
			'data-screen' => 'name',
			'rows' => 4,
			'onkeydown' => 'Screen.keydown(event)',
			'oninput' => 'Screen.input(this)',
			'onrender' => 'Screen.render(this)',
		]);

		$this->assertEquals(['util-field-wrap', 'screen-field'], preg_split('/ +/', $attributes['class'], flags: PREG_SPLIT_NO_EMPTY), 'la classe de l\'écran reste');
		$this->assertEquals(['field-wrap', 40, 'name', 1], [$attributes['id'], $attributes['maxlength'], $attributes['data-screen'], $attributes['rows']], 'ce que l\'écran pose reste, rows excepté');
		$this->assertEquals('MainFieldWrap.keydown(event); Screen.keydown(event)', $attributes['onkeydown'], 'le geste de l\'écran suit celui du socle');
		$this->assertEquals('MainFieldWrap.input(this); Screen.input(this)', $attributes['oninput'], 'le geste de l\'écran suit celui du socle');
		$this->assertEquals('MainFieldWrap.size(this); Screen.render(this)', $attributes['onrender'], 'le geste de l\'écran suit celui du socle');

	}

	private function play(): array {

		static $result = NULL;

		if($result === NULL) {

			$sources = array_map(fn(string $file) => file_get_contents(LIME_DIRECTORY.'/main/'.$file), ['main/static/js/fieldWrap.js', 'learning/static/js/learning.js']);

			$result = \scene\NodeTest::run($this, strtr(self::SCRIPT, ['__SOURCES__' => json_encode($sources)]), 'ce test éprouve le champ qui passe à la ligne');

			$this->assertTrue(isset($result['keys'], $result['paste'], $result['size'], $result['take']), 'node rend les cas');

		}

		return $result;

	}

	private const SCRIPT = <<<'JS'
let sizing = false;
let log = [];

globalThis.CSS = {supports: () => sizing};
globalThis.document = {addEventListener: () => {}};
// learning.js en crée un dès sa déclaration
globalThis.ResizeObserver = class {};

// Un champ d'une ligne : 22 px au repos, deux filets d'un pixel, `content` ce que demande son texte
class Textarea {

	constructor(value = '', content = 60, visible = true) {

		this.text = value;
		this.content = content;
		this.visible = visible;
		this.writes = 0;
		this.selectionStart = value.length;

		const textarea = this;

		this.style = {
			value: '',
			get height() {
				return this.value;
			},
			set height(height) {
				log.push(height === 'auto' ? 'auto' : 'write');
				this.value = height;
			}
		};

	}

	get value() {
		return this.text;
	}

	set value(value) {
		this.text = value;
		this.writes++;
		this.selectionStart = value.length;
	}

	setSelectionRange(start) {
		this.selectionStart = start;
	}

	get offsetHeight() {

		if(this.visible === false) {
			return 0;
		}

		return this.style.value.endsWith('px') ? parseInt(this.style.value) : 22;

	}

	get clientHeight() {
		return this.visible ? this.offsetHeight - 2 : 0;
	}

	get scrollHeight() {
		log.push('read');
		return this.visible ? Math.max(this.content, this.clientHeight) : 0;
	}

}

// Une classe déclarée dans un eval ne vit que dans l'eval : elle se pose sur l'objet global
eval(__SOURCES__.join('\n') + '\nglobalThis.MainFieldWrap = MainFieldWrap; globalThis.LearningObjective = LearningObjective;');

const press = (key, isComposing = false) => {

	let prevented = false;

	MainFieldWrap.keydown({key, isComposing, preventDefault: () => prevented = true});

	return prevented;

};

const keys = {
	'entrée': press('Enter'),
	'entrée qui valide une composition': press('Enter', true),
	'une lettre': press('a'),
	'la tabulation': press('Tab')
};

// Le curseur se pose là où le collage le laisse, juste après le texte collé
const paste = (value, cursor) => {

	const textarea = new Textarea(value);
	textarea.selectionStart = cursor;

	MainFieldWrap.input(textarea);

	return [textarea.value, textarea.selectionStart, textarea.writes];

};

const pasted = {
	'au début': paste('\nSemer sous abri', 1),
	'au milieu': paste('Semer\nsous abri', 6),
	'à la fin': paste('Semer sous abri\n', 16),
	'un retour de Windows': paste('Semer sous\r\nabri', 12),
	'un retour seul d\'un ancien Mac': paste('Semer\rsous abri', 6),
	'plusieurs lignes et leurs blancs': paste('Semer \n\n sous \n abri froid', 15),
	'sans retour': paste('Semer  sous abri ', 3)
};

const one = new Textarea();
MainFieldWrap.size(one);

const tall = new Textarea();
tall.style.value = '200px';
MainFieldWrap.size(tall);

const hidden = new Textarea('', 60, false);
MainFieldWrap.size(hidden);

sizing = true;
const styled = new Textarea();
MainFieldWrap.size(styled);
sizing = false;

const three = [new Textarea('', 60), new Textarea('', 80), new Textarea('', 40)];
log = [];
MainFieldWrap.size(...three);
const order = log.slice();

const typed = new Textarea('Semer');
MainFieldWrap.input(typed);

const size = {
	'un champ': one.style.height,
	'un champ resté plus haut': tall.style.height,
	'un champ caché': hidden.style.height,
	'sous field-sizing': styled.style.height,
	'trois champs': three.map(textarea => textarea.style.height),
	'ordre': order,
	'à la frappe': typed.style.height
};

const added = new Textarea();

globalThis.MainFormRows = {add: () => {}};

const list = {
	lastElementChild: {qs: () => added}
};

const left = {
	parentElement: {qs: selector => (selector === '[data-form-rows]') ? list : {}},
	qs: () => ({}),
	remove: () => {}
};

LearningObjective.take({
	dataset: {label: 'Conduire une pépinière sous abri froid'},
	firstParent: () => left,
	parentElement: {remove: () => {}}
});

const take = {value: added.value, height: added.style.height};

process.stdout.write(JSON.stringify({keys, paste: pasted, size, take}));
JS;

}
?>
