<?php
namespace amap;

/**
 * L'aperçu de « Poser les dates » se recompte à chaque changement de la période, donc à chaque chiffre tapé
 * dans une date. La date encore incomplète, que `shop\DateLib::checkPeriod()` refuse, peut répondre après la date
 * entière : sa réponse effacerait les refus du formulaire et poserait le sien par-dessus le calendrier juste. La
 * dernière demande l'emporte (`Ajax.Query.latest()`), quel que soit l'ordre d'arrivée. Le recompte ne pose aucun
 * verrou, qui couperait le bouton d'envoi le temps de chaque réponse.
 *
 * Le JavaScript livré tourne sous node (`ajax.js` et `distribution.js`), sur un formulaire simulé et un
 * `fetch()` qui répond à chaque période après le délai que la scène lui donne. Les instructions rendues ne sont
 * pas jouées : seul compte ce que l'écran garde, le refus montré, le calendrier et le bouton.
 *
 * Le même banc rejoue les gestes du bureau à travers un recompte : une date décochée le reste, une date cochée
 * en plus ne survit qu'à un changement de période, et le relevé fait à l'arrivée de la réponse ne rend pas au
 * formulaire ce que le recompte venait de lui retirer. « Tout décocher » recommence le choix : le rythme choisi
 * ensuite coche toutes ses dates, chez le bureau comme chez le producteur.
 *
 * Lancement : dev/test package=amap file=DistributionCalendarLatest
 */
class DistributionCalendarLatestTest extends \Test {

	const AJAX = LIME_DIRECTORY.'/framework/util/static/js/ajax.js';
	const DISTRIBUTION = LIME_DIRECTORY.'/commercialisation/amap/static/js/distribution.js';

	const STARTED = '0202-03-01';
	const ENTIRE = '2029-03-01';

	public function testTheEntireDateWinsOverTheLateIncompleteOne(): void {

		$this->assertEquals(
			['refused' => NULL, 'hidden' => FALSE, 'calendar' => [self::ENTIRE], 'counts' => [], 'submitDisabled' => FALSE, 'lockFailed' => FALSE],
			$this->runSteps([['change', self::STARTED], ['change', self::ENTIRE], ['answer', self::ENTIRE], ['answer', self::STARTED]]),
			'le refus de la date incomplète, arrivé après la date entière, ne se montre pas'
		);

	}

	public function testTheEntireDateStillWinsInOrder(): void {

		$this->assertEquals(
			['refused' => NULL, 'hidden' => FALSE, 'calendar' => [self::ENTIRE], 'counts' => [0], 'submitDisabled' => FALSE, 'lockFailed' => FALSE],
			$this->runSteps([['change', self::STARTED], ['answer', self::STARTED], ['change', self::ENTIRE], ['answer', self::ENTIRE]]),
			'dans l\'ordre, le refus de la date incomplète est effacé par la date entière'
		);

	}

	public function testTheLatestRefusalStays(): void {

		$this->assertEquals(
			['refused' => self::STARTED, 'hidden' => TRUE, 'calendar' => [], 'counts' => [0], 'submitDisabled' => TRUE, 'lockFailed' => FALSE],
			$this->runSteps([['change', self::ENTIRE], ['change', self::STARTED], ['answer', self::STARTED], ['answer', self::ENTIRE]]),
			'une période refusée tapée en dernier garde son refus et son bouton coupé, même quand l\'aperçu d\'avant répond après'
		);

	}

	public function testTheButtonStaysOpenDuringARecount(): void {

		$this->assertEquals(
			['refused' => NULL, 'hidden' => FALSE, 'calendar' => [self::ENTIRE], 'counts' => [], 'submitDisabled' => FALSE, 'lockFailed' => FALSE],
			$this->runSteps([['change', self::ENTIRE], ['answer', self::ENTIRE], ['change', self::STARTED]]),
			'pendant le recompte de la seconde période, un clic sur le bouton de création n\'est pas perdu'
		);

	}

	/**
	 * Une date cochée en plus ne survit qu'à un changement de période, une date décochée survit à tout
	 * (`collectGestures()`), y compris quand la réponse arrive sur le calendrier où les gestes ont été relevés.
	 */
	public function testAnExtraDateDoesNotSurviveARhythmChange(): void {

		$this->assertEquals(
			['datesExtra' => [], 'datesUnchecked' => ['2027-03-18'], 'checked' => ['2027-03-04']],
			$this->runGestures(keepExtra: FALSE, uncheckedInFlight: NULL),
			'un changement de rythme retire la date cochée en plus et garde la date décochée'
		);

	}

	public function testAnExtraDateSurvivesAPeriodChange(): void {

		$this->assertEquals(
			['datesExtra' => ['2027-03-11'], 'datesUnchecked' => ['2027-03-18'], 'checked' => ['2027-03-04', '2027-03-11']],
			$this->runGestures(keepExtra: TRUE, uncheckedInFlight: NULL),
			'un changement de période garde la date cochée en plus et la date décochée'
		);

	}

	public function testAGestureInFlightSurvivesTheAnswer(): void {

		$this->assertEquals(
			['datesExtra' => [], 'datesUnchecked' => ['2027-03-18'], 'checked' => []],
			$this->runGestures(keepExtra: FALSE, uncheckedInFlight: '2027-03-04'),
			'une date décochée pendant que la requête est en vol reste décochée dans le calendrier qui arrive'
		);

	}

	public function testARhythmAfterClearingChecksEveryDate(): void {

		$this->assertEquals(
			['datesExtra' => [], 'datesUnchecked' => [], 'checked' => ['2027-03-04', '2027-03-18']],
			$this->runGestures(keepExtra: FALSE, uncheckedInFlight: NULL, cleared: TRUE),
			'le rythme choisi après « Tout décocher » laisse des dates décochées'
		);

		$this->assertEquals(
			['2027-03-04', '2027-03-18'],
			$this->runGestures(keepExtra: TRUE, uncheckedInFlight: NULL, cleared: TRUE)['datesUnchecked'],
			'un changement de période recoche ce que le bureau vient de décocher'
		);

	}

	public function testAProducerRhythmAfterClearingChecksEveryDate(): void {

		$this->assertEquals([], $this->runHolder(['2027-03-04' => FALSE, '2027-03-18' => FALSE], keepExtra: FALSE), 'le rythme choisi après « Tout décocher » laisse des dates décochées');
		$this->assertEquals(['2027-03-18'], $this->runHolder(['2027-03-04' => TRUE, '2027-03-18' => FALSE], keepExtra: FALSE), 'une date décochée seule revient avec le rythme suivant');
		$this->assertEquals(['2027-03-04', '2027-03-18'], $this->runHolder(['2027-03-04' => FALSE, '2027-03-18' => FALSE], keepExtra: TRUE), 'un changement de période recoche ce que le producteur vient de décocher');

	}

	/**
	 * Joue `$steps` dans l'ordre, chaque étape rendue avant la suivante : `change` pose une fin de période et
	 * recompte l'aperçu, `answer` fait répondre la requête de cette fin, par un refus pour la date incomplète,
	 * par un calendrier pour la date entière. L'ordre d'arrivée est celui des étapes, sans minuteur qui
	 * dépendrait de la charge de la machine. Rend le refus encore montré (la fin qu'il vise), si le calendrier
	 * est masqué, les calendriers dessinés, les comptes remis à zéro, si le bouton de création est coupé, et si un
	 * recompte a trouvé le verrou pris.
	 */
	private function runSteps(array $steps): array {

		$script = '
			const vm = require("vm");
			const fs = require("fs");

			const steps = '.json_encode($steps).';
			const pending = {};
			const result = {refused: null, hidden: null, calendar: [], counts: [], submitDisabled: false, lockFailed: false};

			const field = value => ({value: value});

			const calendar = {
				classList: {toggle: (name, force) => { result.hidden = force; }},
				renderInner: html => result.calendar.push(html),
				qsa: () => []
			};

			const attributes = {};

			// Le bouton de création, que `setCount()` coupe à zéro date et qu\'un verrou couperait et rendrait
			const submit = {
				dataset: {labelSingular: "{value}", labelPlural: "{value}", labelNone: "0"},
				innerHTML: "",
				disabled: false,
				setAttribute: name => { if(name === "disabled") { submit.disabled = true; } },
				removeAttribute: name => { if(name === "disabled") { submit.disabled = false; } }
			};

			const form = {
				id: "amap-distribution-create",
				periodEnd: null,
				isConnected: true,
				getAttribute: name => attributes[name] ?? null,
				hasAttribute: name => name in attributes,
				setAttribute: (name, value) => { attributes[name] = value; },
				dispatchEvent: () => {},
				qsa: (selector, callback) => {
					const nodes = (selector === "[type=\"submit\"]") ? [submit] : [];
					if(callback) {
						nodes.forEach(callback);
					}
					return nodes;
				},
				qs: selector => {
					switch(selector) {
						case "[name=\"amap\"]" : return field("1");
						case "[name=\"periodStart\"]" : return field("2027-03-01");
						case "[name=\"periodEnd\"]" : return field(form.periodEnd);
						case "[name=\"datesFrequency\"]" : return field("w1");
						case "#amap-distribution-calendar" : return calendar;
						case "[type=\"submit\"]" : return submit;
					}
					return null;
				}
			};

			const answer = body => ({ok: true, status: 200, headers: {get: () => null}, text: () => Promise.resolve(JSON.stringify(body))});

			const fakeFetch = url => {

				const end = new URLSearchParams(url.split("?")[1]).get("periodEnd");
				const body = (end === '.json_encode(self::ENTIRE).') ? {calendar: end} : {errors: end};

				return new Promise(resolve => { pending[end] = () => resolve(answer(body)); });

			};

			'.$this->load('() => { result.refused = null; }').'

			// Un refus de la période arrive en instructions, que le formulaire montre sous ses champs
			context.Ajax.Query.prototype.renderOk = json => {
				if(json.errors !== undefined) {
					result.refused = json.errors;
				}
				return Promise.resolve(json.errors !== undefined);
			};

			const Distribution = context.AmapDistribution;
			const setCount = Distribution.setCount;

			// Le calendrier rendu compte une date, le refus n\'en compte aucune
			Object.assign(Distribution, {
				getUnchecked: () => new Map(),
				updateCount: form => setCount.call(Distribution, form, 1),
				setCount: (form, count) => {
					result.counts.push(count);
					setCount.call(Distribution, form, count);
				}
			});

			const change = end => {

				form.periodEnd = end;

				try {
					Distribution.refreshCollectionCalendar(form, true);
				} catch(error) {
					if(error !== "LOCK_FAILED") {
						throw error;
					}
					result.lockFailed = true;
				}

			};

			// Une réponse se rend par une suite de promesses, toutes tenues avant le tour suivant de la boucle
			const settle = () => new Promise(resolve => setTimeout(resolve, 0));

			(async () => {

				for(const [step, end] of steps) {

					if(step === "change") {
						change(end);
					} else {
						pending[end]();
					}

					await settle();

				}

				result.submitDisabled = submit.disabled;

				process.stdout.write(JSON.stringify(result));
				process.exit(0);

			})();
		';

		return $this->evalNode($script) ?? [];

	}

	/**
	 * Rejoue les gestes du bureau sur trois jeudis dont le rythme coche le premier et le dernier : le 11 est
	 * coché en plus, le 18 décoché, puis le calendrier se recompte, sur un changement de période quand
	 * `$keepExtra` est vrai, de rythme sinon. `$uncheckedInFlight` est une date décochée pendant que la requête
	 * est en vol, et `$cleared` décoche tout avant le recompte. Le serveur simulé coche les dates du rythme moins les
	 * décochées, et les dates en plus, comme `DistributionLib::getCollectionCalendar()`. Rend les gestes envoyés et
	 * les dates cochées à la fin.
	 */
	private function runGestures(bool $keepExtra, ?string $uncheckedInFlight, bool $cleared = FALSE): array {

		$script = '
			const vm = require("vm");
			const fs = require("fs");

			const rhythm = ["2027-03-04", "2027-03-18"];
			const result = {datesExtra: null, datesUnchecked: null, checked: []};

			const field = value => ({value: value});
			const box = (value, checked) => ({value: value, checked: checked, defaultChecked: checked, disabled: false});

			let boxes = [box("2027-03-04", true), box("2027-03-11", false), box("2027-03-18", true)];
			boxes[1].checked = true;
			boxes[2].checked = false;

			if('.json_encode($cleared).') {
				boxes.forEach(node => { node.checked = false; });
			}

			const calendar = {
				classList: {toggle: () => {}},
				renderInner: html => { boxes = JSON.parse(html).map(([value, checked]) => box(value, checked)); }
			};

			const form = {
				id: "amap-distribution-create",
				isConnected: true,
				getAttribute: () => null,
				hasAttribute: () => false,
				setAttribute: () => {},
				dispatchEvent: () => {},
				qsa: (selector, callback) => {
					const nodes = selector.includes("[name=\"dates[]\"]") ? boxes : [];
					if(callback) {
						nodes.forEach(callback);
					}
					return nodes;
				},
				qs: selector => {
					switch(selector) {
						case "[name=\"amap\"]" : return field("1");
						case "[name=\"periodStart\"]" : return field("2027-03-01");
						case "[name=\"periodEnd\"]" : return field("2027-03-31");
						case "[name=\"datesFrequency\"]" : return field("w2");
						case "[name=\"dates[]\"]:checked:not(:disabled)" : return boxes.find(node => node.checked) ?? null;
						case "#amap-distribution-calendar" : return calendar;
					}
					return null;
				}
			};

			let respond = null;

			const fakeFetch = url => {

				const query = new URLSearchParams(url.split("?")[1]);

				result.datesExtra = query.getAll("datesExtra[]");
				result.datesUnchecked = query.getAll("datesUnchecked[]");

				const rendered = ["2027-03-04", "2027-03-11", "2027-03-18"].map(date => [
					date,
					rhythm.includes(date) ? (result.datesUnchecked.includes(date) === false) : result.datesExtra.includes(date)
				]);

				const body = {calendar: JSON.stringify(rendered)};

				return new Promise(resolve => {
					respond = () => resolve({ok: true, status: 200, headers: {get: () => null}, text: () => Promise.resolve(JSON.stringify(body))});
				});

			};

			'.$this->load('() => {}').'

			context.Ajax.Query.prototype.renderOk = () => Promise.resolve(false);

			const Distribution = context.AmapDistribution;
			Distribution.updateCount = () => {};

			const settle = () => new Promise(resolve => setTimeout(resolve, 0));

			(async () => {

				Distribution.refreshCollectionCalendar(form, '.json_encode($keepExtra).');

				const inFlight = '.json_encode($uncheckedInFlight).';
				boxes.filter(node => node.value === inFlight).forEach(node => { node.checked = false; });

				respond();
				await settle();

				result.checked = boxes.filter(node => node.checked).map(node => node.value);

				process.stdout.write(JSON.stringify(result));
				process.exit(0);

			})();
		';

		return $this->evalNode($script) ?? [];

	}

	/**
	 * « Choisir les dates » d'un producteur : recompte le calendrier sur des dates du rythme dans l'état de
	 * `$checked`, et rend les dates décochées que le formulaire envoie.
	 */
	private function runHolder(array $checked, bool $keepExtra): array {

		return $this->evalNode('
			const vm = require("vm");
			const fs = require("fs");

			const field = value => ({value: value});
			const boxes = Object.entries('.json_encode($checked).').map(([value, checked]) => ({value: value, checked: checked, disabled: false, dataset: {rhythm: "1"}}));

			const form = {
				isConnected: true,
				getAttribute: () => null,
				hasAttribute: () => false,
				setAttribute: () => {},
				dispatchEvent: () => {},
				qsa: (selector, callback) => (selector.includes("distributions[]") ? boxes : []).forEach(callback),
				qs: selector => (selector === "[name=\"distributions[]\"]:checked:not(:disabled)") ? (boxes.find(node => node.checked) ?? null) : field("1")
			};

			const fakeFetch = url => {
				process.stdout.write(JSON.stringify(new URLSearchParams(url.split("?")[1]).getAll("distributionsUnchecked[]")));
				process.exit(0);
			};

			'.$this->load('() => {}').'

			context.AmapDistribution.refreshHolderCalendar(form, '.json_encode($keepExtra).');
		') ?? ['sans réponse'];

	}

	/**
	 * Charge `ajax.js` et `distribution.js` dans un contexte de node dont `fetch()` est le `fakeFetch` du
	 * scénario, et où le formulaire efface ses refus par `$hideErrors`.
	 */
	private function load(string $hideErrors): string {

		return '
			const context = vm.createContext({
				window: {addEventListener: () => {}},
				document: {delegateEventListener: () => {}, addEventListener: () => {}, dispatchEvent: () => {}},
				CustomEvent: class {},
				HTMLFormElement: class {},
				Headers: Headers,
				AbortSignal: AbortSignal,
				AbortController: AbortController,
				DOMException: DOMException,
				URLSearchParams: URLSearchParams,
				FormData: FormData,
				setTimeout: setTimeout,
				clearTimeout: clearTimeout,
				fetch: fakeFetch,
				Lime: {
					Alert: {
						hideErrors: '.$hideErrors.'
					}
				}
			});

			vm.runInContext(fs.readFileSync('.json_encode(self::AJAX).', "utf8") + ";globalThis.Ajax = Ajax;", context);
			vm.runInContext(fs.readFileSync('.json_encode(self::DISTRIBUTION).', "utf8") + ";globalThis.AmapDistribution = AmapDistribution;", context);
		';

	}

}
?>
