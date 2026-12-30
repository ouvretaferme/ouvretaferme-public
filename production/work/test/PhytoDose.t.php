<?php
namespace work;

/**
 * Une dose autorisée compte jusqu'à quatre décimales (0,0175 L/hL, 0,0625 L/ha) :
 * - elle s'affiche entière, une dose arrondie pouvant dépasser celle que l'autorisation donne ;
 * - les champs où elle se saisit, ou qu'elle remplit d'office, l'acceptent : un navigateur refuse l'envoi d'une valeur qui
 *   n'est pas un multiple du pas de son champ.
 *
 * Lancement : dev/test package=work file=PhytoDose
 */
class PhytoDoseTest extends \Test {

	/** Les doses à quatre décimales du catalogue E-Phy, puis des doses courantes */
	private const DOSES = [
		'0,0175' => 0.0175,
		'0,0045' => 0.0045,
		'0,1255' => 0.1255,
		'0,0625' => 0.0625,
		'0,125' => 0.125,
		'2,5' => 2.5,
		'20' => 20.0,
	];

	private function getText(string $html): string {
		return str_replace("\u{00A0}", ' ', strip_tags($html));
	}

	/** Le champ accepte-t-il cette dose, selon la règle du navigateur : un multiple du pas, compté depuis le minimum */
	private function assertFieldAccepts(string $html, string $name, float $dose): void {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
		$input = $document->querySelector('input[name="'.$name.'"]');

		if($input === NULL) {
			$this->assertTrue(FALSE, 'le champ '.$name.' existe');
			return;
		}

		$this->assertEquals($dose, (float)$input->getAttribute('value'), 'le champ '.$name.' porte la dose '.$dose);

		$steps = ($dose - (float)$input->getAttribute('min')) / (float)$input->getAttribute('step');
		$this->assertTrue(abs($steps - round($steps)) < 0.000001, 'le champ '.$name.' accepte la dose '.$dose);

	}

	public function testDoseIsNeverRounded(): void {

		foreach(self::DOSES as $text => $dose) {
			$this->assertEquals($text.' L/ha', $this->getText(RoutineUi::getPhytoDose($dose, 'L/ha')), 'la dose s\'affiche entière');
			$this->assertEquals($text.' L/hL', $this->getText(RoutineUi::getDose($dose, 'L/hL')), 'et dans la liste des doses autorisées');
		}

	}

	public function testDefaultDoseFieldAcceptsAuthorizedDose(): void {

		$form = new \util\FormUi();

		foreach(self::DOSES as $dose) {

			$eTool = new Tool([
				'structure' => new \structure\Structure(['id' => 1]),
				'name' => 'Produit saisi à la main',
				'routineName' => 'phyto',
				'routineValue' => ['dose' => $dose, 'unit' => 'L/ha', 'water' => 200, 'readyToUse' => FALSE],
				'ePhyto' => new \reference\Phyto(),
				'cPhytoUsage' => new \Collection(),
				'phytoManual' => TRUE,
				'phytoQuery' => NULL,
				'phytoReprise' => FALSE,
				'phytoTasks' => 0,
				'phytoTasksKept' => 0,
				'eToolPhytoSame' => new Tool(),
			]);

			$this->assertFieldAccepts(new RoutineUi()->getFieldPhyto($form, $eTool), 'routineValue[dose]', $dose);

		}

	}

	public function testTreatmentFieldAcceptsAuthorizedDose(): void {

		$form = new \util\FormUi();

		foreach(self::DOSES as $dose) {

			$eTask = new \series\Task([
				'action' => new Action(),
				'treatment' => ['dose' => $dose, 'unit' => 'L/ha', 'water' => 200],
				'cProduct?' => fn() => new \Collection(),
			]);

			$this->assertFieldAccepts(new \series\TaskUi()->getTreatmentField($form, $eTask, NULL), 'treatment[dose]', $dose);

		}

	}

	/** La page de l'intervention : le champ pour qui peut la modifier, la dose écrite pour les autres */
	public function testTaskPageKeepsAuthorizedDose(): void {

		foreach(self::DOSES as $text => $dose) {

			$this->assertFieldAccepts($this->getTaskPage($dose, canWrite: TRUE), 'treatment[dose]', $dose);
			$this->assertTrue(str_contains($this->getText($this->getTaskPage($dose, canWrite: FALSE)), 'Dose de '.$text.' L/ha'), 'la page de l\'intervention écrit la dose '.$text);

		}

	}

	public function testPlanningKeepsAuthorizedDose(): void {

		foreach(self::DOSES as $text => $dose) {

			$eTool = new Tool(['id' => 1, 'name' => 'Produit saisi à la main', 'vignette' => NULL, 'action' => new Action(), 'routineName' => 'phyto', 'routineValue' => ['unit' => 'L/ha', 'readyToUse' => FALSE]]);

			$eTask = new \series\Task([
				'treatment' => ['dose' => $dose, 'unit' => 'L/ha', 'water' => 200],
				'cProduct?' => fn() => new \Collection([$eTool]),
				'toolsUses' => [],
				'toolsTaken' => [],
				'cTool?' => fn() => new \Collection(),
			]);

			$this->assertTrue(str_contains($this->getText(new \series\TaskUi()->getTaskTools($eTask)), ' · '.$text.' L/ha · 200 L/ha'), 'le planning écrit la dose '.$text);

		}

	}

	private function getTaskPage(float $dose, bool $canWrite): string {

		$eStructure = $canWrite ?
			new class(['id' => 1]) extends \structure\Structure { public function canPlanning(): bool { return TRUE; } } :
			new class(['id' => 1]) extends \structure\Structure { public function canPlanning(): bool { return FALSE; } };

		$eTask = new \series\Task([
			'id' => 1,
			'structure' => $eStructure,
			'series' => new \series\Series(),
			'eToolPhyto' => new Tool(['id' => 1, 'name' => 'Produit saisi à la main']),
			'cToolSprayer' => new \Collection(),
			'treatment' => ['dose' => $dose, 'unit' => 'L/ha', 'water' => 200],
			'treatmentShown' => ['dose' => $dose, 'unit' => 'L/ha', 'water' => 200, 'spray' => FALSE, 'area' => 0.0, 'quantity' => 0.0, 'waterTotal' => 0.0, 'eToolSprayer' => new Tool(), 'tanks' => []],
			'treatmentStart' => NULL,
			'treatmentStop' => NULL,
			'treatmentReentry' => NULL,
			'treatmentBbch' => NULL,
		]);

		return new \series\TaskUi()->displayTreatment($eTask, new \Collection());

	}

}
?>
