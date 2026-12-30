<?php
namespace selling;

/**
 * L'échéance d'une facture suit sa date, d'après le délai et la fin de mois que règle la structure : le formulaire la
 * calcule à son ouverture, et `invoice.js` la recalcule quand la date change. Les deux rendent le même jour.
 * Ce qui est éprouvé :
 * - la fin de mois reste dans le mois de la date, un 29, un 30 et un 31 compris ;
 * - le délai en jours tombe juste quand l'heure change entre la date et l'échéance, dans les deux sens ;
 * - une échéance saisie n'est pas recalculée, et une date vidée vide l'échéance.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=InvoiceDueDate
 */
class InvoiceDueDateTest extends \catalog\CatalogFixtureTest {

	/** Un fuseau qui change d'heure, et deux qui n'en changent pas, de part et d'autre du temps universel. */
	const TIMEZONES = ['Europe/Paris', 'America/Guadeloupe', 'Indian/Reunion'];

	protected function getTransactionModel(): \ModuleModel {
		return new ConfigurationModel();
	}

	public function tearDown(): void {
		parent::tearDown();
		ConfigurationLib::forgetAll();
	}

	/** @return array [date de la facture, délai en jours, fin de mois, échéance attendue] */
	private function getCases(): array {

		return [
			'fin de mois, un 31 avant un mois de 28 jours' => ['2027-01-31', NULL, TRUE, '2027-01-31'],
			'fin de mois, un 30 avant un mois de 28 jours' => ['2027-01-30', NULL, TRUE, '2027-01-31'],
			'fin de mois, un 29 avant un mois de 28 jours' => ['2027-01-29', NULL, TRUE, '2027-01-31'],
			'fin de mois, un 31 avant un mois de 30 jours' => ['2027-05-31', NULL, TRUE, '2027-05-31'],
			'fin de mois, un mois ordinaire' => ['2027-01-15', NULL, TRUE, '2027-01-31'],
			'fin de mois, passage à l\'heure d\'été avant la fin du mois' => ['2027-03-15', NULL, TRUE, '2027-03-31'],
			'fin de mois, un 31 décembre' => ['2027-12-31', NULL, TRUE, '2027-12-31'],
			'30 jours fin de mois, un délai qui tombe un 31' => ['2027-01-01', 30, TRUE, '2027-01-31'],
			'30 jours, sans changement d\'heure' => ['2027-05-03', 30, FALSE, '2027-06-02'],
			'30 jours, passage à l\'heure d\'été' => ['2027-03-15', 30, FALSE, '2027-04-14'],
			'30 jours, passage à l\'heure d\'hiver' => ['2027-10-15', 30, FALSE, '2027-11-14'],
			'0 jour' => ['2027-01-31', 0, FALSE, '2027-01-31']
		];

	}

	/** Le champ « échéance » d'une facture à créer, tel que le formulaire le rend. */
	private function getField(string $date, ?int $days, bool $month): \DOMElement {

		ConfigurationLib::updateProperty($this->eStructure, 'invoiceDueDays', $days);
		ConfigurationLib::updateProperty($this->eStructure, 'invoiceDueMonth', $month);

		// En mémoire, sans build() : le champ ne lit que la date de la facture et le réglage de sa structure
		$eInvoice = new Invoice([
			'structure' => $this->eStructure,
			'date' => $date,
		]);

		$dom = new \DOMDocument();
		$dom->loadHTML('<?xml encoding="utf-8"?>'.new \util\FormUi()->dynamicField($eInvoice, 'dueDate'), LIBXML_NOERROR);

		return new \DOMXPath($dom)->query('//input[@name="dueDate"]')->item(0);

	}

	public function testDueDate(): void {

		$cases = $this->getCases();
		$inputs = [];

		foreach($cases as $case => [$date, $days, $month, $expected]) {

			$field = $this->getField($date, $days, $month);

			$this->assertEquals($expected, $field->getAttribute('value'), 'à l\'ouverture du formulaire : '.$case);

			$inputs[] = [$date, $field->getAttribute('data-due-days'), $field->getAttribute('data-due-month'), '0'];

		}

		foreach(self::TIMEZONES as $timezone) {

			$results = $this->change($inputs, $timezone);

			if($this->assertEquals(count($cases), count($results), $timezone.' : une échéance par cas') === FALSE) {
				return;
			}

			foreach(array_keys($cases) as $position => $case) {
				$this->assertEquals($cases[$case][3], $results[$position], 'au changement de date, '.$timezone.' : '.$case);
			}

		}

	}

	public function testDueDateEntered(): void {

		$this->assertEquals(
			['saisie', '', '2027-01-31'],
			$this->change([
				['2027-01-31', '30', '1', '1'],
				['', '30', '1', '0'],
				['2027-01-31', '', '1', '0']
			], 'Europe/Paris'),
			'l\'échéance saisie reste, la date vidée la vide, et sans saisie elle suit la date'
		);

	}

	/**
	 * Change la date dans un formulaire réduit à ses champs, sous l'écouteur de `invoice.js`.
	 *
	 * @param array $inputs Par cas : la date saisie, `data-due-days`, `data-due-month`, et « 1 » quand l'échéance a été saisie
	 */
	private function change(array $inputs, string $timezone): array {

		$source = file_get_contents(LIME_DIRECTORY.'/commercialisation/selling/static/js/invoice.js');

		$script = '
			const listeners = {};
			const nodes = {};
			const window = {addEventListener: () => {}};
			const document = {
				delegateEventListener: (type, selector, listener) => listeners[type + " " + selector] = listener,
				addEventListener: () => {},
			};
			const qs = selector => nodes[selector] ?? null;

			'.$source.'

			process.stdout.write(JSON.stringify('.json_encode($inputs).'.map(([date, dueDays, dueMonth, user]) => {
				const input = {dataset: {dueDays, dueMonth}, value: "saisie"};
				nodes["#invoice-dates"] = {dataset: {user}};
				nodes["#invoice-dates [name=\"dueDate\"]"] = input;
				listeners["input #invoice-dates [name=\"date\"]"]({target: {value: date}});
				return input.value;
			})));
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve l\'échéance d\'une facture', environment: ['TZ' => $timezone]);

	}

}
?>
