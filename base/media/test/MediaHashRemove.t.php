<?php
namespace media;

/**
 * « Retirer cette photo » vide le cadre d'un type sans élément, menu ouvert, donc porté sous `body` hors du cadre
 * (`Lime.Dropdown.open()`, `framework/util/static/js/lime.js`).
 *
 * `mediaHash.js` et le script de chaque type tournent dans node sur un arbre factice : un cadre, son champ caché, son
 * bouton, et la liste du bouton sous `body`. Le placement de la liste par `Lime.Dropdown` est repris ici, non joué.
 *
 * Lancement : dev/test package=media file=MediaHashRemove
 */
class MediaHashRemoveTest extends \Test {

	private const array SCRIPTS = [
		'maintenance-done' => 'base/media/static/js/maintenanceDone.js',
		'learning-quiz' => 'base/media/static/js/learningQuiz.js',
		'trial-photo' => 'base/media/static/js/trialPhoto.js'
	];

	public function testRemoveEmptiesTheFrameOfTheOpenMenu(): void {

		foreach(self::SCRIPTS as $type => $script) {

			$result = $this->play($type, $script);

			if($result === NULL) {
				continue;
			}

			$this->assertEquals('', $result['clicked']['value'], $type.' : le champ posté par le formulaire est vide');
			$this->assertEquals('', $result['clicked']['image'], $type.' : l\'image quitte le cadre');
			$this->assertEquals(TRUE, $result['clicked']['empty'], $type.' : le cadre redevient vide');
			$this->assertEquals(TRUE, $result['clicked']['removeHidden'], $type.' : le menu ne propose plus de retirer une photo absente');

			$this->assertEquals('autre', $result['other']['value'], $type.' : la photo d\'un autre cadre du formulaire reste');
			$this->assertEquals(FALSE, $result['other']['removeHidden'], $type.' : et son menu propose toujours de la retirer');

		}

	}

	public function testUploadOffersTheRemovalAgain(): void {

		foreach(self::SCRIPTS as $type => $script) {

			$result = $this->play($type, $script);

			if($result === NULL) {
				continue;
			}

			$this->assertEquals('neuf', $result['uploaded']['value'], $type.' : la photo envoyée après un retrait est celle que le formulaire poste');
			$this->assertEquals(FALSE, $result['uploaded']['removeHidden'], $type.' : le menu propose de la retirer');

		}

	}

	public function testMenuCarriesTheRemoval(): void {

		foreach([new MaintenanceDoneUi(), new LearningQuizUi(), new \trial\PhotoFileUi()] as $uiMedia) {

			$h = $uiMedia->getHashCamera('photo', 'photo', NULL, '4rem', '4rem');

			$this->assertTrue(preg_match('/<a data-action="media-hash-remove"/', $h) === 1, $uiMedia::class.' : le menu porte le geste que mediaHash.js écoute');

		}

	}

	/**
	 * Deux cadres du même type, chacun avec sa photo, le menu du premier ouvert : le retrait se clique dans ce menu, puis
	 * une photo neuve s'envoie dans le même cadre, menu refermé.
	 */
	private function play(string $type, string $script): ?array {

		return $this->evalNode('
			const vm = require("vm");
			const fs = require("fs");

			class Node {

				constructor(classes, parent, data = {}) {

					this.classes = new Set(classes);
					this.parent = parent;
					this.data = data;
					this.children = [];
					this.style = {};
					this.classList = {toggle: (name, on) => on ? this.classes.add(name) : this.classes.delete(name)};

					parent?.children.push(this);

				}

				// Un sélecteur absent de la table lève : un changement de mediaHash.js se relit ici au lieu de passer à vide.
				matches(selector) {

					const matchers = {
						".media-image-upload[data-type]": () => this.classes.has("media-image-upload"),
						".media-image-upload[data-type=\"'.$type.'\"]": () => this.classes.has("media-image-upload") && this.data.type === "'.$type.'",
						"input[type=\"hidden\"]": () => this.data.hidden === true,
						".media-image-content": () => this.classes.has("media-image-content"),
						".media-image-dropdown": () => this.classes.has("media-image-dropdown"),
						".dropdown-list": () => this.classes.has("dropdown-list"),
						"[data-action=\"media-hash-remove\"], .dropdown-divider": () => this.data.action === "media-hash-remove" || this.classes.has("dropdown-divider")
					};

					if(matchers[selector] === undefined) {
						throw new Error("Sélecteur inconnu : "+ selector);
					}

					return matchers[selector]();

				}

				closest(selector) {
					return this.matches(selector) ? this : this.firstParent(selector);
				}

				firstParent(selector) {

					let node = this;

					while((node = node.parent) !== null) {
						if(node.matches(selector)) {
							return node;
						}
					}

					return null;

				}

				all(selector) {
					return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.all(selector)]);
				}

				qs(selector) {
					return this.all(selector)[0] ?? null;
				}

				qsa(selector, callback) {
					this.all(selector).forEach(callback);
				}

			}

			const listeners = {};

			const context = vm.createContext({
				document: {delegateEventListener: (event, selector, listener) => listeners[event +" "+ selector] = listener},
				Lime: {Dropdown: {getListFromButton: button => button.list}}
			});

			// La classe `Media` du produit ne porte ici que son registre, seul lu par les types.
			vm.runInContext("class Media { static classes = {}; } this.Media = Media;", context);

			["base/media/static/js/mediaHash.js", '.json_encode($script).'].forEach(file => vm.runInContext(fs.readFileSync('.json_encode(LIME_DIRECTORY.'/').' + file, "utf8"), context));

			const body = new Node([], null);

			const camera = (hash) => {

				const frame = new Node(["media-image-upload", "media-image-yes"], body, {type: '.json_encode($type).'});

				const input = new Node([], frame, {hidden: true});
				input.value = hash;

				const content = new Node(["media-image-content"], frame);
				content.style.backgroundImage = "url("+ hash +")";

				const button = new Node(["media-image-dropdown"], frame);
				const list = new Node(["dropdown-list"], frame);

				button.list = list;
				list.button = button;

				const remove = new Node([], list, {action: "media-hash-remove"});
				new Node(["dropdown-divider"], list);

				const file = new Node([], list);

				const move = (parent) => {
					list.parent.children = list.parent.children.filter(node => node !== list);
					list.parent = parent;
					parent.children.push(list);
				};

				return {
					remove: remove,
					file: file,
					open: () => move(body),
					close: () => move(frame),
					read: () => ({
						value: input.value,
						image: content.style.backgroundImage,
						empty: frame.classes.has("media-image-upload-empty"),
						removeHidden: remove.classes.has("hide")
					})
				};

			};

			const clicked = camera("photo");
			const other = camera("autre");

			clicked.open();
			listeners["click a[data-action=\"media-hash-remove\"]"].call(clicked.remove, {preventDefault: () => {}});

			const result = {clicked: clicked.read(), other: other.read()};

			clicked.close();
			new (context.Media.classes['.json_encode($type).'])().onUploaded(clicked.file, null, {media: {hash: "neuf", urls: {m: "neuf"}}});

			result.uploaded = clicked.read();

			console.log(JSON.stringify(result));
		');

	}

}
?>
