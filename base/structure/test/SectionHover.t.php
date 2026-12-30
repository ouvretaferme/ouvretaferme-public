<?php
namespace structure;

/**
 * Un univers du menu ouvert par le survol reste ouvert au premier clic, quel que soit le temps écoulé, et le clic
 * suivant le referme (`Structure.changeSection()`). Au doigt, le premier toucher ouvre et le second referme.
 *
 * Le script de la structure joue dans node, sur un `<body>` et une horloge factices : chaque geste rend l'univers
 * ouvert après lui. La place du menu à chaque largeur est dans la feuille et se juge dans Chrome.
 *
 * Lancement : dev/test package=structure file=SectionHover
 */
class SectionHoverTest extends \Test {

	const SCREEN = 'production';
	const SALE = 'commercialisation';
	const MANAGEMENT = 'accounting';

	public function testFirstClickKeepsNextCloses(): void {

		$this->assertEquals(
			[self::SALE, self::SALE, self::SALE, NULL, self::SALE],
			$this->play('tablet', [['hover', self::SALE], ['wait', 5000], ['click', self::SALE], ['click', self::SALE], ['click', self::SALE]]),
			'cinq secondes après le survol, le premier clic garde l\'univers ouvert, le deuxième le referme, le troisième le rouvre'
		);

		$this->assertEquals(
			[self::SALE, self::SALE, NULL],
			$this->play('tablet', [['hover', self::SALE], ['click', self::SALE], ['click', self::SALE]]),
			'aussitôt après le survol, le deuxième clic referme aussi'
		);

	}

	public function testColumnReturnsToTheScreen(): void {

		$this->assertEquals(
			[self::SALE, self::SALE, self::SALE, self::SCREEN],
			$this->play('column', [['hover', self::SALE], ['wait', 5000], ['click', self::SALE], ['click', self::SALE]]),
			'dans la colonne, le deuxième clic revient à l\'univers de l\'écran'
		);

		$this->assertEquals(
			[self::SCREEN, self::SCREEN, self::SCREEN],
			$this->play('column', [['hover', self::SCREEN], ['click', self::SCREEN], ['click', self::SCREEN]]),
			'l\'univers de l\'écran ne se referme pas'
		);

	}

	public function testOpenedByAClick(): void {

		$this->assertEquals(
			[NULL, self::SALE, NULL],
			$this->play('tablet', [['pass', self::SALE], ['click', self::SALE], ['click', self::SALE]]),
			'un clic donné avant la fin du délai de survol ouvre, le suivant referme'
		);

		$this->assertEquals(
			[self::SALE, self::SALE, NULL],
			$this->play('tablet', [['click', self::SALE], ['hover', self::SALE], ['click', self::SALE]]),
			'le retour du pointeur sur un univers ouvert par un clic ne lui rend pas un premier clic'
		);

	}

	public function testPointerComesBackBeforeAnyClick(): void {

		$this->assertEquals(
			[self::SALE, self::SALE, self::SALE, NULL],
			$this->play('tablet', [['hover', self::SALE], ['hover', self::SALE], ['click', self::SALE], ['click', self::SALE]]),
			'un second survol de l\'univers ouvert laisse son premier clic à venir'
		);

	}

	public function testTouch(): void {

		$this->assertEquals(
			[self::SALE, NULL, self::MANAGEMENT],
			$this->play('tablet', [['touch', self::SALE], ['touch', self::SALE], ['touch', self::MANAGEMENT]]),
			'le premier toucher ouvre, le second referme'
		);

		$this->assertEquals(
			[NULL, self::SALE, NULL],
			$this->play('phone', [['hover', self::SALE], ['touch', self::SALE], ['touch', self::SALE]]),
			'dans la barre du téléphone, le survol n\'ouvre rien et le second toucher referme la feuille'
		);

	}

	public function testOldHoverIsForgotten(): void {

		$this->assertEquals(
			[self::SALE, NULL, self::SALE, NULL],
			$this->play('tablet', [['hover', self::SALE], ['leave', NULL], ['touch', self::SALE], ['touch', self::SALE]]),
			'après la sortie de l\'en-tête'
		);

		$this->assertEquals(
			[self::SALE, self::MANAGEMENT, self::SALE, NULL],
			$this->play('tablet', [['hover', self::SALE], ['key', 'ArrowRight'], ['key', 'ArrowLeft'], ['click', self::SALE]]),
			'après un aller et retour aux flèches'
		);

		$this->assertEquals(
			[self::SALE, NULL, self::SALE, NULL],
			$this->play('tablet', [['hover', self::SALE], ['load', NULL], ['touch', self::SALE], ['touch', self::SALE]]),
			'après une navigation, dont la réponse retire l\'univers ouvert du corps de la page'
		);

		$this->assertEquals(
			[self::SALE, self::SALE, NULL, self::SALE, self::SALE, NULL],
			$this->play('tablet', [['hover', self::SALE], ['click', self::SALE], ['load', NULL], ['hover', self::SALE], ['click', self::SALE], ['click', self::SALE]]),
			'un nouveau survol après une navigation redonne un premier clic'
		);

	}

	/** L'univers ouvert après chaque geste, `NULL` quand aucun ne l'est, sur un écran de Production. */
	private function play(string $screen, array $steps): array {

		return $this->evalNode('
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(LIME_DIRECTORY.'/base/structure/static/js/structure.js').', "utf8");

			const screen = '.json_encode($screen).';
			const template = "structure structure-production structure-phone";

			let now = 0;
			let timers = [];

			const wait = time => {
				now += time;
				const due = timers.filter(timer => timer.at <= now);
				timers = timers.filter(timer => timer.at > now);
				due.forEach(timer => timer.callback());
			};

			const body = {
				dataset: {template},
				classList: {contains: () => false},
				matches: selector => selector === "[data-template~=\"structure-phone\"]",
			};

			const tokens = ["home", "production", "commercialisation", "accounting"].map(section => ({dataset: {section}}));

			const context = vm.createContext({
				document: {body, activeElement: body, addEventListener() {}, delegateEventListener() {}},
				window: {matchMedia: query => ({matches: query.startsWith("not all") ? screen === "phone" : screen === "column"})},
				performance: {now: () => now},
				setTimeout: (callback, delay) => {
					const timer = {callback, at: now + delay};
					timers.push(timer);
					return timer;
				},
				clearTimeout: cleared => { timers = timers.filter(timer => timer !== cleared); },
				qs: () => null,
				qsa: (selector, callback) => {
					if(selector.includes("[data-section]")) {
						tokens.forEach(callback);
					}
				},
			});

			vm.runInContext(source + ";this.Structure = Structure;", context);

			const change = (section, event, delay) => context.Structure.changeSection({dataset: {section}}, event, delay);

			const gestures = {
				hover: section => { change(section, "mouseenter", 200); wait(300); },
				pass: section => { change(section, "mouseenter", 200); wait(50); context.Structure.clearSection(); },
				click: section => { change(section, "click"); wait(0); },
				touch: section => { change(section, "mouseenter", 200); change(section, "click"); wait(0); },
				wait: wait,
				key: key => context.Structure.changeArrowSection({key}),
				leave: () => context.Structure.leaveSection(),
				load: () => { delete body.dataset.section; body.dataset.template = template; },
			};

			process.stdout.write(JSON.stringify('.json_encode($steps).'.map(([gesture, value]) => {
				gestures[gesture](value);
				return body.dataset.section ?? null;
			})));
		') ?? [];

	}

}
