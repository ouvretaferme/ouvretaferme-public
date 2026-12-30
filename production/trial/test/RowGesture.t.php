<?php
namespace trial;

require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';

/**
 * Ce qu'un rang des critères, des variétés et des participants d'un essai propose, d'après l'état de l'essai et le sien :
 * les entrées du menu qu'il ouvre au téléphone, sa case de sélection, et le numéro qu'un déplacement réécrit.
 *
 * Lancement : dev/test package=trial file=RowGesture
 */
class RowGestureTest extends SaisieDecorTest {

	use \main\ListPressFixture;

	const UPDATE_CRITERION = '/trial/criterion:update?id=';
	const DELETE_CRITERION = '/trial/criterion:doDelete';

	/** Un critère commun ne se modifie pas, un critère de l'équipe si, et les deux se retirent. La note globale reste. */
	public function testCriteriaOfADraft(): void {

		$eTrial = $this->createTrial();
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::NUMBER, 'name' => 'Poids', 'unit' => 'g'])->ok());

		$rows = $this->getCriterionRows($eTrial);
		$cCriterionCommon = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e->isCommon());

		$this->assertDecorPresent($cCriterionCommon->notEmpty(), 'un critère commun à la tomate');

		$eCriterion = $this->getCriterion($eTrial, 'Poids');

		$this->assertMenu([self::UPDATE_CRITERION.$eCriterion['id'], self::DELETE_CRITERION], $rows[$eCriterion['id']], 'un critère de l\'équipe');
		$this->assertMenu([self::DELETE_CRITERION], $rows[$cCriterionCommon->first()['id']], 'un critère commun');
		$this->assertMenu([], $rows['overall'], 'la note globale');

	}

	/** Lancé, un essai laisse encore retirer un critère sans le modifier. Clôturé, il ne laisse plus rien faire. */
	public function testCriteriaFollowTheTrial(): void {

		$eTrial = $this->createOpenTrial([[['type' => Criterion::NUMBER, 'name' => 'Poids', 'unit' => 'g'], []]]);
		$id = $this->getCriterion($eTrial, 'Poids')['id'];

		$this->assertMenu([self::DELETE_CRITERION], $this->getCriterionRows($eTrial)[$id], 'un critère d\'un essai lancé');

		TrialLib::close($eTrial);

		$this->assertMenu([], $this->getCriterionRows(TrialLib::getById($eTrial['id']))[$id], 'un critère d\'un essai clôturé');

	}

	public function testVarieties(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Variété A');

		$eVariety = $this->getVariety($eTrial, 'Variété A');

		$this->assertMenu(['/trial/variety:update?id='.$eVariety['id'], '/trial/variety:doDelete'], $this->getVarietyRows($eTrial)[$eVariety['id']], 'une variété d\'un essai en préparation');

		$eTrialOpen = $this->createOpenTrial();

		$this->assertMenu([], $this->getVarietyRows($eTrialOpen)[$this->getVariety($eTrialOpen, 'Variété A')['id']], 'une variété d\'un essai lancé');

	}

	/** `MainSort.renumber()` réécrit chaque numéro dans l'ordre de la liste : un seul par rang, et rien d'autre avec lui. */
	public function testNumbersFollowTheMove(): void {

		$eTrial = $this->createTrial();

		foreach(['Variété A', 'Variété B', 'Variété C'] as $name) {
			$this->assertTrue($this->createVariety($eTrial, $name)->ok());
		}

		$ids = array_values(VarietyLib::getByTrial($eTrial)->getIds());
		$this->assertEquals([$ids[0] => ['1'], $ids[1] => ['2'], $ids[2] => ['3']], array_map($this->getNumbers(...), $this->getVarietyRows($eTrial)));

		VarietyLib::updatePositions($eTrial, array_reverse($ids));
		$this->assertEquals([$ids[2] => ['1'], $ids[1] => ['2'], $ids[0] => ['3']], array_map($this->getNumbers(...), $this->getVarietyRows($eTrial)));

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::TEXT, 'name' => 'Port'])->ok());
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::TEXT, 'name' => 'Feuillage'])->ok());

		$idsCriterion = array_values(CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e['overall'] === FALSE)->getIds());
		CriterionLib::updatePositions($eTrial, array_reverse($idsCriterion));

		$numbers = ['overall' => ['1']];

		foreach(array_reverse($idsCriterion) as $position => $id) {
			$numbers[$id] = [(string)($position + 2)];
		}

		$this->assertEquals($numbers, array_map($this->getNumbers(...), $this->getCriterionRows($eTrial)), 'la note globale reste la première');

	}

	/**
	 * Seul qui n'a pas terminé se coche, et la barre porte la case qui coche toute la liste : au téléphone, la carte
	 * cache la sienne et celle de la tête.
	 */
	public function testParticipants(): void {

		$eTrial = $this->createOpenTrial();
		ParticipantLib::start($this->getParticipant($eTrial, $this->eUserMember));
		ParticipantLib::finish($this->getParticipant($eTrial, $this->eUserMember));

		$eParticipantFinished = $this->getParticipant($eTrial, $this->eUserMember);
		$eParticipant = $this->getParticipant($eTrial, $this->eUserStaff);

		$document = $this->getParticipants($eTrial);
		$rows = $this->getParticipantRows($document);

		$this->assertEquals([(string)$eParticipant['id']], $this->getChecks($rows[$eParticipant['id']]), 'qui n\'a pas terminé se coche');
		$this->assertEquals([], $this->getChecks($rows[$eParticipantFinished['id']]), 'qui a terminé ne se coche pas');

		$this->assertIdleRows(1, 1, $document->body->innerHTML, 'la feuille du socle atténue qui a terminé');

		$list = $document->querySelector('[data-batch="#batch-trial-participant"]');

		$this->assertTrue($list !== NULL and $list->hasAttribute('data-list-press'), 'un appui long coche un rang');
		$this->assertEquals(1, count($document->querySelectorAll('#batch-trial-participant .batch-all')), 'la barre coche toute la liste');

		foreach([$eParticipant, $eParticipantFinished] as $e) {
			$this->assertMenu([ParticipantUi::urlCorrect($e), '/trial/participant:doDelete'], $rows[$e['id']], 'un participant d\'un essai lancé');
		}

		TrialLib::close($eTrial);

		$document = $this->getParticipants(TrialLib::getById($eTrial['id']));

		$this->assertEquals([], $this->getChecks($document->querySelector('#trial-participants')), 'clôturé, plus personne ne se coche');
		$this->assertEquals(0, count($document->querySelectorAll('[data-list-press]')), 'et l\'appui long part avec les cases');

	}

	/** Avant le lancement, un participant n'a pas de saisie à lire : son menu ne propose que le retrait. */
	public function testParticipantOfADraft(): void {

		$eTrial = $this->createTrial();
		$this->assertTrue($this->invite($eTrial, [$this->eUserMember])->ok());

		$row = $this->getParticipantRows($this->getParticipants($eTrial))[$this->getParticipant($eTrial, $this->eUserMember)['id']];

		$this->assertMenu(['/trial/participant:doDelete'], $row, 'un participant d\'un essai en préparation');
		$this->assertEquals(0, count($row->querySelectorAll('.dropdown-divider')), 'un geste seul n\'a pas de trait au-dessus de lui');

	}

	/** « Tout sélectionner » coche la liste d'où qu'on la touche, la barre étant hors d'elle, et saute les cases éteintes. */
	public function testSelectAll(): void {

		$file = json_encode(__DIR__.'/../static/js/trial.js');

		$calls = $this->evalNode('

			const vm = require("vm");
			const list = {name: "list"};
			const calls = [];

			const context = vm.createContext({
				document: {delegateEventListener: () => {}, addEventListener: () => {}},
				window: {addEventListener: () => {}},
				qs: selector => selector === "[data-batch=\\"#batch-trial-participant\\"]" ? list : null,
				CheckboxField: {all: (node, checked, selector) => calls.push([node && node.name, checked, selector])},
				Batch: {changeSelection: group => calls.push([group])},
			});

			vm.runInContext(require("fs").readFileSync('.$file.', "utf8") + "; this.TrialParticipants = TrialParticipants;", context);
			context.TrialParticipants.toggleSelection({checked: true, firstParent: () => null});

			process.stdout.write(JSON.stringify(calls));
		');

		$this->assertEquals([['list', TRUE, '[name="batch[]"]:not(:disabled)'], ['#batch-trial-participant']], $calls);

	}

	/**
	 * Un rang qui a un menu l'ouvre au toucher, où qu'on le touche ; un rang sans menu ne s'ouvre pas.
	 */
	private function assertMenu(array $expected, \Dom\Element $row, string $message): void {

		$urls = array_map(
			fn(\Dom\Element $item) => $item->getAttribute('href') ?? $item->getAttribute('data-ajax'),
			iterator_to_array($row->querySelectorAll('.dropdown-list > a.dropdown-item'))
		);

		$this->assertEquals($expected, $urls, $message.' : les entrées du menu');
		$this->assertEquals($expected !== [], $row->querySelector('.util-table-row-menu[data-dropdown]') !== NULL, $message.' : la roue du rang');
		$this->assertEquals($expected !== [], $row->classList->contains('util-table-row-open'), $message.' : le rang ouvre son menu au toucher');

	}

	/** @return string[] */
	private function getNumbers(\Dom\Element $row): array {
		return array_map(fn(\Dom\Element $number) => $number->textContent, iterator_to_array($row->querySelectorAll('[data-sort-number]')));
	}

	/** @return string[] */
	private function getChecks(\Dom\Element $element): array {
		return array_map(fn(\Dom\Element $input) => $input->getAttribute('value'), iterator_to_array($element->querySelectorAll('input[name="batch[]"]')));
	}

	/** Les rangs dans l'ordre de la liste, par critère, la note globale sous la clé `overall`. */
	private function getCriterionRows(Trial $eTrial): array {

		$cCriterion = CriterionLib::getByTrial($eTrial);
		CriterionLib::fillValueCounts($eTrial, $cCriterion);

		return $this->getRows(new CriterionUi()->getList($eTrial, $cCriterion), '#trial-criteria .util-table-row', fn(\Dom\Element $row) => $row->getAttribute('data-sort-id') ?? 'overall');

	}

	private function getVarietyRows(Trial $eTrial): array {
		return $this->getRows(new VarietyUi()->getList($eTrial, VarietyLib::getByTrial($eTrial)), '#trial-varieties [data-sort-id]', fn(\Dom\Element $row) => $row->getAttribute('data-sort-id'));
	}

	private function getParticipants(Trial $eTrial): \Dom\HTMLDocument {
		return $this->getDocument(new ParticipantUi()->getList($eTrial, ParticipantLib::getByTrial($eTrial), new \Collection()));
	}

	/** Le retrait est de tous les menus, et nomme son participant. */
	private function getParticipantRows(\Dom\HTMLDocument $document): array {

		$rows = [];

		foreach($document->querySelectorAll('#trial-participants .util-table-row') as $row) {
			$rows[$row->querySelector('[post-id]')->getAttribute('post-id')] = $row;
		}

		return $rows;

	}

	private function getRows(string $html, string $selector, \Closure $getKey): array {

		$rows = [];

		foreach($this->getDocument($html)->querySelectorAll($selector) as $row) {
			$rows[$getKey($row)] = $row;
		}

		return $rows;

	}

	private function getDocument(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
	}

}
?>
