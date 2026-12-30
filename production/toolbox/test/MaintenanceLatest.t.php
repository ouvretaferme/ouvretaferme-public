<?php
namespace toolbox;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Prochaine fois » suit la date et le compteur que l'on saisit dans « Entretien fait », et se relit quand la saisie se
 * pose. L'échéance montrée est celle de la dernière saisie, dans le panneau où elle a été faite.
 *
 * Sans base : le matériel et son entretien sont faits à la main, les panneaux et les réponses passent par l'interface.
 *
 * Lancement : dev/test package=toolbox file=MaintenanceLatest
 */
class MaintenanceLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testNextIsTheOneOfTheLastValue(): void {

		$this->assertEquals(['à 1 500 h'], $this->play('
			click(get(`[name="meterUpdate"][value="1"]`));
			type(get(`[name="value"]`), "1200");
			await wait(300);
			type(get(`[name="value"]`), "1250");
			await wait(300);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [getNext()];
		'), 'l\'échéance d\'un compteur à 1 200 h, arrivée après, ne remplace pas celle à 1 250 h');

	}

	public function testOneRequestCarriesTheWholeValue(): void {

		$this->assertEquals([['1', '1250']], $this->play('
			click(get(`[name="meterUpdate"][value="1"]`));
			["1", "12", "125", "1250"].forEach(value => type(get(`[name="value"]`), value));
			await wait(1000);
			return requests.map(({body}) => [body.get("meterUpdate"), body.get("value")]);
		'), 'le compteur tapé chiffre après chiffre ne se demande qu\'une fois, entier');

	}

	public function testAnswerStaysInItsPanel(): void {

		$this->assertEquals(['à 900 h'], $this->play('
			click(get(`[name="meterUpdate"][value="1"]`));
			type(get(`[name="value"]`), "1200");
			await wait(300);
			open(screens.other);
			await answer(0, answers.first);
			return [getNext()];
		'), 'l\'échéance demandée pour la vidange ne s\'écrit pas dans l\'entretien ouvert depuis');

	}

	private function play(string $scenario): ?array {

		$eEquipment = new Equipment(['tool' => new \work\Tool(['name' => 'Tracteur']), 'meter' => Equipment::HOURS, 'eEquipmentReadingLast' => new EquipmentReading()]);

		$getPanel = fn(string $name, int $next): string => new MaintenanceDoneUi()->create(new MaintenanceDone([
			'structure' => new \structure\Structure(['id' => PHP_INT_MAX]),
			'equipment' => $eEquipment,
			'maintenance' => new Maintenance(['id' => PHP_INT_MAX, 'name' => $name]),
			'date' => \Clock::date(), 'value' => NULL, 'cost' => NULL, 'comment' => NULL, 'photo' => NULL,
			'valueRequired' => FALSE, 'meterUpdate' => FALSE,
			'eMaintenanceConfiguration' => new MaintenanceConfiguration(), 'cUserTime' => new \Collection(),
		]), [$next, NULL])->body;

		$getAnswer = fn(int $next): array => $this->getScreenAnswer('toolbox/maintenanceDone', 'next', ['e' => ['equipment' => $eEquipment], 'next' => [$next, NULL]]);

		return $this->playScreen(
			['production/toolbox/static/js/maintenance.js'],
			['first' => $getPanel('Vidange', 1250), 'other' => $getPanel('Graissage', 900)],
			['first' => $getAnswer(1450), 'last' => $getAnswer(1500)],
			'
				// Les espaces d\'un nombre sont insécables
				const getNext = () => get("#maintenance-done-next .form-control-field").textContent.replace(/\s/g, " ");

				open(screens.first);
			'.$scenario
		);

	}

}
?>
