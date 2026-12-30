<?php
namespace amap;

/**
 * Prendre plusieurs dates en glissant la souris, sur « Choisir les dates » d'un producteur, « Poser les dates » et
 * « Modifier les dates » (`AmapDistributionDrag`, `distribution.js`).
 *
 * Le JavaScript livré tourne sous node, sur un calendrier simulé où chaque date est une lettre : `1` cochée, `0`
 * libre, `L` et `l` verrouillées, cochée ou non, `x` barrée, donc sans case. Le banc tient le rôle du navigateur : un
 * relâché sur la date de l'appui est suivi d'un clic, et ce clic bascule la case si rien ne l'arrête.
 *
 * Lancement : dev/test package=amap file=DistributionDrag
 */
class DistributionDragTest extends \Test {

	const DISTRIBUTION = LIME_DIRECTORY.'/commercialisation/amap/static/js/distribution.js';

	public function testADragTakesEveryDateOnTheThreeCalendars(): void {

		foreach(['amap-producer-holder', 'amap-distribution-create', 'amap-distribution-update'] as $form) {

			$this->assertEquals(
				['dates' => '01111', 'changes' => 3],
				$this->play('00010', [['down', 1], ['move', 2], ['move', 4], ['up', 4]], $form),
				'sur #'.$form.', les dates de l\'appui au relâché sont cochées, et chaque case changée le dit une fois'
			);

		}

		$this->assertEquals(
			['dates' => '00010', 'changes' => 0],
			$this->play('00010', [['down', 1], ['move', 4], ['up', 4]], 'amap-distribution-cancel'),
			'un autre formulaire ne prend pas le geste'
		);

	}

	public function testADragGoesBackwards(): void {

		$this->assertEquals(
			['dates' => '01110', 'changes' => 3],
			$this->play('00000', [['down', 3], ['move', 1], ['up', 1]]),
			'à rebours, la plage est la même'
		);

	}

	public function testADragFromACheckedDateUnchecks(): void {

		$this->assertEquals(
			['dates' => '10001', 'changes' => 2],
			$this->play('11011', [['down', 1], ['move', 3], ['up', 3]]),
			'parti d\'une date cochée, le geste décoche'
		);

	}

	public function testGoingBackRestoresTheDatesLeft(): void {

		$this->assertEquals(
			'11010',
			$this->play('00010', [['down', 0], ['move', 4], ['move', 1], ['up', 1]])['dates'],
			'les dates quittées reprennent chacune leur état d\'avant le geste, cochée ou libre'
		);

	}

	public function testALockedOrCrossedOutDateIsCrossedUnchanged(): void {

		$this->assertEquals(
			['dates' => '1Llx1', 'changes' => 2],
			$this->play('0Llx0', [['down', 0], ['move', 1], ['move', 3], ['move', 4], ['up', 4]]),
			'une date verrouillée ou barrée reste ce qu\'elle est, et n\'arrête pas la plage'
		);

		foreach([1, 2, 3] as $start) {

			$this->assertEquals(
				['dates' => '0Llx0', 'changes' => 0],
				$this->play('0Llx0', [['down', $start], ['move', 4], ['up', 4]]),
				'l\'appui sur la date n°'.$start.', verrouillée ou barrée, ne commence aucun geste'
			);

		}

	}

	public function testADragEndingWhereItStartedKeepsItsDate(): void {

		$this->assertEquals(
			['dates' => '01000', 'changes' => 3],
			$this->play('00000', [['down', 1], ['move', 2], ['move', 1], ['up', 1]]),
			'le clic qui suit le relâché ne décoche pas la date de départ'
		);

		$this->assertEquals(
			'00000',
			$this->play('00000', [['down', 1], ['move', 2], ['move', 1], ['up', 1], ['down', 1], ['up', 1]])['dates'],
			'le clic d\'après, lui, bascule la case'
		);

	}

	public function testASimpleClickStaysNative(): void {

		$this->assertEquals(
			['dates' => '01000', 'changes' => 1],
			$this->play('00000', [['down', 1], ['move', 1], ['up', 1]]),
			'un clic sans quitter la date bascule la case une seule fois'
		);

	}

	/**
	 * Espace sur une case émet un clic sans appui de souris : rien de ce que laisse un glisser terminé ailleurs, ou
	 * coupé par le navigateur, ne doit l'écarter.
	 */
	public function testTheKeyboardStillWorksAfterADrag(): void {

		$this->assertEquals(
			'11100',
			$this->play('00000', [['down', 1], ['move', 2], ['up', 2], ['click', 0]])['dates'],
			'après un glisser fini sur une autre date, la case prise au clavier se coche'
		);

		$this->assertEquals(
			'11000',
			$this->play('00000', [['down', 1], ['move', 2], ['move', 1], ['up', 1], ['click', 0]])['dates'],
			'après un glisser revenu à son départ, un seul clic est écarté'
		);

		$this->assertEquals(
			'11000',
			$this->play('00000', [['down', 1], ['move', 2], ['move', 1], ['cancel', 1], ['click', 0]])['dates'],
			'après un glisser coupé, la case prise au clavier se coche'
		);

	}

	public function testTheMouseLeavingTheCalendarChangesNothing(): void {

		$this->assertEquals(
			'01100',
			$this->play('00000', [['down', 1], ['move', 2], ['move', NULL], ['up', NULL], ['move', 4]])['dates'],
			'hors des dates la plage reste où elle est, et le relâché finit le geste'
		);

		$this->assertEquals(
			['dates' => '00000', 'changes' => 0],
			$this->play('00000', [['down', 1], ['move', 1], ['move', NULL], ['up', NULL]]),
			'un appui relâché hors des dates sans en avoir gagné une autre s\'abandonne, comme un clic'
		);

	}

	public function testAHoverAfterALostReleaseChangesNothing(): void {

		$this->assertEquals(
			['dates' => '01100', 'changes' => 2],
			$this->play('00000', [['down', 1], ['move', 2], ['hover', 3], ['hover', 4], ['move', 4]]),
			'sans bouton appuyé le geste est fini : les dates déjà prises restent, le survol n\'en prend pas d\'autre'
		);

	}

	public function testAFingerOnlyTaps(): void {

		$this->assertEquals(
			['dates' => '00000', 'changes' => 0],
			$this->play('00000', [['down', 1, 'touch'], ['move', 3], ['up', 3]]),
			'un doigt qui glisse fait défiler la page, sans prendre de date'
		);

		$this->assertEquals(
			['dates' => '01000', 'changes' => 1],
			$this->play('00000', [['down', 1, 'touch'], ['up', 1]]),
			'un tap prend sa date'
		);

		$this->assertEquals(
			['dates' => '00000', 'changes' => 0],
			$this->play('00000', [['down', 1, 'mouse', 2], ['move', 3], ['up', 3]]),
			'le bouton droit de la souris non plus ne prend rien'
		);

	}

	/**
	 * Joue des gestes sur un calendrier : `down` (date, pointeur, bouton), `move` et `up` (date, NULL hors du
	 * calendrier), `hover`, un déplacement sans bouton appuyé, `cancel`, et `click` seul, celui du clavier.
	 */
	private function play(string $dates, array $steps, string $form = 'amap-distribution-create'): array {

		return $this->evalNode('
			const vm = require("vm");
			const fs = require("fs");

			const formId = '.json_encode($form).';
			const listeners = {};
			const listen = (type, selector, listener) => (listeners[type] ??= []).push({selector: selector, listener: listener});

			let changes = 0;
			let pointed = null;

			const form = {
				qsa: selector => days
					.map(day => day.field)
					.filter(field => field !== null && (selector.includes(":not(:disabled)") === false || field.disabled === false))
			};

			const days = '.json_encode(str_split($dates)).'.map(state => {

				const day = {
					closest: selector => (selector === ".util-date") ? day : null,
					contains: node => (node === day),
					firstParent: selector => (selector === "form") ? form : null
				};

				day.field = (state === "x") ? null : {
					checked: ["1", "L"].includes(state),
					disabled: ["L", "l"].includes(state),
					closest: day.closest,
					dispatchEvent: event => { changes += (event.type === "change") ? 1 : 0; }
				};

				return day;

			});

			const context = vm.createContext({
				document: {
					delegateEventListener: listen,
					addEventListener: (type, listener) => listen(type, null, listener),
					elementFromPoint: () => pointed
				},
				window: {addEventListener: () => {}},
				Event: Event
			});

			vm.runInContext(fs.readFileSync('.json_encode(self::DISTRIBUTION).', "utf8"), context);

			// Un écouteur délégué ne reçoit que les événements partis d\'une date de son formulaire
			const fire = (type, day, properties = {}) => {

				const event = {
					type: type,
					target: day,
					clientX: 0,
					clientY: 0,
					defaultPrevented: false,
					preventDefault: () => { event.defaultPrevented = true; },
					...properties
				};

				(listeners[type] ?? []).forEach(({selector, listener}) => {
					if(selector === null) {
						listener(event);
					} else if(day !== null && selector.split(", ").includes("#" + formId + " .util-date")) {
						event.delegateTarget = day;
						listener(event);
					}
				});

				return event;

			};

			const click = day => {

				if(fire("click", day).defaultPrevented || day.field === null || day.field.disabled) {
					return;
				}

				day.field.checked = !day.field.checked;
				changes++;

			};

			let pressed = null;

			'.json_encode($steps).'.forEach(([type, index, pointerType = "mouse", button = 0]) => {

				const day = (index === null) ? null : days[index];

				switch(type) {

					case "down" :
						pressed = {day: day, button: button};
						fire("pointerdown", day, {pointerType: pointerType, button: button});
						break;

					case "move" :
					case "hover" :
						pointed = day;
						fire("pointermove", day, {buttons: (type === "move") ? 1 : 0});
						break;

					case "up" :
						fire("pointerup", day);
						if(day !== null && pressed.day === day && pressed.button === 0) {
							click(day);
						}
						break;

					case "cancel" :
						fire("pointercancel", day);
						break;

					case "click" :
						click(day);
						break;

				}

			});

			console.log(JSON.stringify({
				dates: days.map(({field}) => (field === null) ? "x" : (field.disabled ? (field.checked ? "L" : "l") : (field.checked ? "1" : "0"))).join(""),
				changes: changes
			}));
		');

	}

}
?>
