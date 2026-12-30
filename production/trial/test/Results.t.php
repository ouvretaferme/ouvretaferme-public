<?php
namespace trial;

/**
 * Ce qu'un participant lit d'un essai clôturé que le groupe n'a pas publié : sa réponse, et la moyenne à partir
 * de trois fermes qui ont répondu sur la même case. Le compte porte sur les fermes et non sur les comptes, ne
 * regarde que les réponses données, et rien de ce qui sort ne dit combien ont répondu sous le seuil. Puis les
 * états de l'essai et du participant qui ouvrent ou ferment cette lecture.
 *
 * Lancement : dev/test package=trial file=Results
 */
class ResultsTest extends ResultsDecorTest {

	/**
	 * La case que lit le premier compte, ou celui de `$position`.
	 */
	private function read(Trial $eTrial, string $variety, string $criterion, int $position = 0): array {

		[, $cCriterion] = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[$position]));

		return $cCriterion[$this->readCriterion($eTrial, $criterion)['id']]['results'][$this->getVariety($eTrial, $variety)['id']];

	}

	private function readValue(Trial $eTrial, string $variety = 'Variété A', string $criterion = 'overall'): ?float {

		$value = $this->read($eTrial, $variety, $criterion)['value'];

		return ($value === NULL) ? NULL : round($value, 2);

	}

	/**
	 * La moyenne parait à la troisième ferme qui a répondu. Avant, seule la réponse du lecteur se lit.
	 */
	public function testThirdFarmOpensTheAverage(): void {

		$this->giveFarms([[\structure\FixtureLib::F1], [\structure\FixtureLib::F2], [\structure\FixtureLib::F3]]);

		$eTrial = $this->openTrial(5);
		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3]]);

		$cell = $this->read($eTrial, 'Variété A', 'overall');
		$this->assertEquals([2, NULL], [$cell['answer'], $cell['value']], 'cinq inscrites dont deux ont noté : sa note, et pas de moyenne');

		$this->answer($eTrial, 'Variété A', 'overall', [2 => ['rating' => 5]]);

		$cell = $this->read($eTrial, 'Variété A', 'overall');
		$this->assertEquals([2, 3.33], [$cell['answer'], round($cell['value'], 2)], 'à trois, la moyenne de 2, 3 et 5');
		$this->assertEquals(3, $this->read($eTrial, 'Variété A', 'overall', 1)['answer'], 'une autre ferme lit sa propre note');

	}

	/**
	 * Le seuil se compte case par case : ni la variété ni le critère d'à côté n'en ouvrent une autre.
	 */
	public function testFloorIsCountedByCell(): void {

		$eTrial = $this->openTrial(3, [[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []]]);

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3], ['rating' => 4]]);
		$this->answer($eTrial, 'Variété B', 'overall', [['rating' => 2], ['rating' => 3]]);
		$this->answer($eTrial, 'Variété A', 'Poids moyen', [['number' => '10'], ['number' => '20']]);
		$this->answer($eTrial, 'Variété B', 'Poids moyen', [['number' => '10'], ['number' => '20'], ['number' => '60']]);

		$this->assertEquals([3.0, NULL, NULL, 30.0], [
			$this->readValue($eTrial, 'Variété A', 'overall'),
			$this->readValue($eTrial, 'Variété B', 'overall'),
			$this->readValue($eTrial, 'Variété A', 'Poids moyen'),
			$this->readValue($eTrial, 'Variété B', 'Poids moyen'),
		], 'trois comptes sans ferme valent trois fermes, sur les deux seules cases où les trois ont répondu');

	}

	/**
	 * Deux associés d'une même ferme n'en valent qu'une, même si l'un des deux l'a quittée depuis.
	 */
	public function testAssociatesCountForOneFarm(): void {

		$this->giveFarms([[\structure\FixtureLib::F1], [\structure\FixtureLib::F1], [\structure\FixtureLib::F2], [\structure\FixtureLib::F3]]);

		$eTrial = $this->openTrial(4);
		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3], ['rating' => 4]]);

		$this->assertEquals(NULL, $this->readValue($eTrial), 'trois comptes, deux fermes');

		// Sans build() : une adhésion gardée après un départ, telle que `MemberLib::deleteInternal()` la laisse.
		$updated = \structure\Member::model()
			->whereUser($this->users[1])
			->whereStructure(new \structure\Structure(['id' => \structure\FixtureLib::F1]))
			->update(['status' => \structure\Member::OUT, 'role' => new \structure\Role()]);

		$this->assertEquals(1, $updated, 'le témoin : l\'associé a quitté la ferme');
		$this->assertEquals(NULL, $this->readValue($eTrial), 'il la représente encore');

		$this->answer($eTrial, 'Variété A', 'overall', [3 => ['rating' => 5]]);
		$this->assertEquals(3.5, $this->readValue($eTrial), 'une troisième ferme ouvre la moyenne des quatre comptes');

	}

	/**
	 * Une personne membre de deux fermes les réunit, avec tous leurs associés.
	 */
	public function testFarmsAreLinkedStepByStep(): void {

		$this->giveFarms([
			[\structure\FixtureLib::F1, \structure\FixtureLib::F2],
			[\structure\FixtureLib::F1],
			[\structure\FixtureLib::F2],
			[\structure\FixtureLib::F3],
			[\structure\FixtureLib::F4],
		]);

		$eTrial = $this->openTrial(5);
		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 1], ['rating' => 2], ['rating' => 3], ['rating' => 4]]);

		$this->assertEquals(NULL, $this->readValue($eTrial), 'quatre comptes sur trois fermes, dont deux réunies');

		$this->answer($eTrial, 'Variété A', 'overall', [4 => ['rating' => 5]]);
		$this->assertEquals(3.0, $this->readValue($eTrial), 'une ferme de plus');

	}

	/**
	 * Ce qui n'est pas une réponse ne compte pas : une remarque seule, un poids sans son nombre de plants, une
	 * variété non cultivée.
	 */
	public function testOnlyAnswersCount(): void {

		$eTrial = $this->openTrial(4, [
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasNote' => 1], []],
			[['type' => Criterion::YIELD, 'name' => 'Rendement mesuré', 'yieldBasis' => Criterion::PLANT], []],
		]);

		$this->answer($eTrial, 'Variété A', 'Poids moyen', [['number' => '10'], ['number' => '20'], ['note' => 'Pesée oubliée']]);
		$this->answer($eTrial, 'Variété A', 'Rendement mesuré', [['weight' => '12', 'quantity' => '4'], ['weight' => '6', 'quantity' => '4'], ['weight' => '9']]);

		ParticipantVarietyLib::updateNotGrown($this->getParticipant($eTrial, $this->users[3]), $this->getVariety($eTrial, 'Variété A'), TRUE, FALSE);

		$this->assertEquals([NULL, NULL], [$this->readValue($eTrial, criterion: 'Poids moyen'), $this->readValue($eTrial, criterion: 'Rendement mesuré')], 'deux réponses, une remarque ou un poids seul, une variété non cultivée');
		$this->assertEquals([FALSE, TRUE], [$this->read($eTrial, 'Variété A', 'Poids moyen')['notGrown'], $this->read($eTrial, 'Variété A', 'Poids moyen', 3)['notGrown']], 'la variété non cultivée ne se dit qu\'à qui l\'a dite');

		$this->answer($eTrial, 'Variété A', 'Poids moyen', [2 => ['number' => '60']]);
		$this->answer($eTrial, 'Variété A', 'Rendement mesuré', [2 => ['weight' => '18', 'quantity' => '4']]);

		$this->assertEquals([30.0, 3.0], [$this->readValue($eTrial, criterion: 'Poids moyen'), $this->readValue($eTrial, criterion: 'Rendement mesuré')], 'la troisième réponse donnée ouvre les deux moyennes');

	}

	/**
	 * Aucune case ne porte autre chose que la réponse du lecteur et le résumé, au-dessus du seuil comme en dessous,
	 * et aucun texte ni aucune photo n'a de ligne.
	 */
	public function testNothingElseComesOut(): void {

		$eTrial = $this->openTrial(3, [
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
			[['type' => Criterion::DATE, 'name' => 'Première récolte'], []],
			[['type' => Criterion::TEXT, 'name' => 'Observations'], []],
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->answer($eTrial, 'Variété A', 'Poids moyen', [['number' => '10'], ['number' => '20'], ['number' => '60']]);
		$this->answer($eTrial, 'Variété A', 'Première récolte', [['date' => '2026-07-20'], ['date' => '2026-07-02'], ['date' => '2026-07-08']]);
		$this->answer($eTrial, 'Variété A', 'Observations', [1 => ['text' => 'Belle tenue']]);

		[$cVariety, $cCriterion] = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0]));

		$this->assertTrue($cCriterion->offsetExists($this->getCriterion($eTrial, 'Poids moyen')['id']), 'le témoin : le critère chiffré est là');
		$this->assertFalse($cCriterion->offsetExists($this->getCriterion($eTrial, 'Observations')['id']), 'le critère texte n\'y est pas');
		$this->assertFalse($cCriterion->offsetExists($this->getCriterion($eTrial, 'Aspect')['id']), 'le critère photo non plus');

		$cells = 0;

		foreach($cCriterion as $eCriterion) {

			$this->assertFalse($eCriterion->offsetExists('axis'), $eCriterion['name'].' : pas d\'axe, qui part du minimum et du maximum');

			foreach($eCriterion['results'] as $result) {
				$cells++;
				$this->assertEquals(['answer', 'notGrown', 'value', 'choices'], array_keys($result), $eCriterion['name'].' : la réponse du lecteur et le résumé, rien de plus');
			}

		}

		$this->assertEquals($cCriterion->count() * $cVariety->count(), $cells, 'toutes les cases ont été lues');
		$this->assertEquals('2026-07-08', $this->read($eTrial, 'Variété A', 'Première récolte')['value'], 'la date médiane');

	}

	/**
	 * L'écran d'un participant : sa réponse dans chaque type, la moyenne ou « Moins de 3 fermes », et le nom d'aucun autre.
	 */
	public function testScreen(): void {

		$eTrial = $this->openTrial(3, [
			[['type' => Criterion::DATE, 'name' => 'Première récolte'], []],
			[['type' => Criterion::BOOLEAN, 'name' => 'À recultiver'], []],
			[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Couleur'], ['name' => ['Rouge vif', 'Orange pâle']]],
		]);

		[$red] = $this->getCriterion($eTrial, 'Couleur')['cCriterionChoice']->getIds();

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3], ['rating' => 5]]);
		$this->answer($eTrial, 'Variété A', 'Première récolte', [['date' => '2026-07-20'], ['date' => '2026-07-02'], ['date' => '2026-07-08']]);
		$this->answer($eTrial, 'Variété A', 'À recultiver', [['boolean' => '1'], ['boolean' => '1'], ['boolean' => '0']]);
		$this->answer($eTrial, 'Variété A', 'Couleur', [['choices' => [$red]], ['choices' => [$red]], ['choices' => [$red]]]);
		$this->answer($eTrial, 'Variété B', 'À recultiver', [['boolean' => '0'], ['boolean' => '1']]);

		$cells = $this->readCells($eTrial);
		$masked = s("Moins de {value} fermes", 3);

		$this->assertEquals('3,3', $cells['overall']['Variété A'][1], 'la note moyenne');
		$this->assertEquals([\util\DateUi::textual('2026-07-20', \util\DateUi::DAY_MONTH), \util\DateUi::textual('2026-07-08', \util\DateUi::DAY_MONTH)], $cells['Première récolte']['Variété A'], 'sa date, puis la médiane');
		$this->assertEquals([s("Oui"), s("{value} %", 67)], $cells['À recultiver']['Variété A'], 'son oui, puis la part de oui');
		$this->assertEquals([s("Non"), $masked], $cells['À recultiver']['Variété B'], 'à deux fermes, sa réponse seule');
		$this->assertEquals(['Rouge vif', 'Rouge vif'], $cells['Couleur']['Variété A'], 'son choix, puis le plus cité');
		$this->assertEquals([strip_tags(\util\TextUi::none()), $masked], $cells['Couleur']['Variété B'], 'sans aucune réponse, la même phrase qu\'à deux fermes');

		$eVariety = $this->getVariety($eTrial, 'Variété B');
		$this->setUser($this->users[0]);
		ParticipantVarietyLib::updateNotGrown($this->getParticipant($eTrial, $this->users[0]), $eVariety, TRUE, corrected: FALSE);
		$this->setUser($this->eUserStaff);

		$this->assertEquals([s("Non cultivée"), $masked], $this->readCells($eTrial)['À recultiver']['Variété B'], 'non cultivée, elle le dit');

	}

	/**
	 * Aucune case n'atteint trois fermes : une seule phrase, au lieu de la même sur chaque ligne de chaque critère. Une
	 * seule case qui l'atteint, un choix compris, rend l'écran entier.
	 */
	public function testNothingToShare(): void {

		$eTrial = $this->openTrial(3, [
			[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Couleur'], ['name' => ['Rouge vif', 'Orange pâle']]],
		]);

		[$red] = $this->getCriterion($eTrial, 'Couleur')['cCriterionChoice']->getIds();

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3]]);
		$this->answer($eTrial, 'Variété B', 'overall', [1 => ['rating' => 5], 2 => ['rating' => 4]]);
		$this->answer($eTrial, 'Variété A', 'Couleur', [['choices' => [$red]], ['choices' => [$red]]]);

		$criteria = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0]))[1]->count();

		$read = function() use($eTrial): array {
			$html = new SynthesisUi()->getForParticipant($eTrial, ...SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0])));
			return [str_contains($html, s("Moins de {value} fermes ont répondu pour chacune des variétés.", 3)), substr_count($html, '<table ')];
		};

		$this->assertEquals([TRUE, 0], $read(), 'trois participants, deux fermes au plus sur chaque case');

		$this->answer($eTrial, 'Variété A', 'Couleur', [2 => ['choices' => [$red]]]);
		$this->assertEquals([FALSE, $criteria], $read(), 'une case atteint le seuil : un tableau par critère');

	}

	/**
	 * Les deux valeurs de chaque case de l'écran du premier compte, par critère et par variété, en texte.
	 */
	private function readCells(Trial $eTrial): array {

		[$cVariety, $cCriterion] = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0]));

		$html = new SynthesisUi()->getForParticipant($eTrial, $cVariety, $cCriterion);

		foreach([1, 2] as $position) {
			$name = $this->users[$position]->getName();
			$this->assertTrue($name !== '' and str_contains($html, $name) === FALSE, 'le compte '.$position.' n\'est pas nommé');
		}

		$cells = [];

		foreach($cCriterion as $criterionId => $eCriterion) {

			$name = $eCriterion['overall'] ? 'overall' : $eCriterion['name'];
			$section = explode('</section>', explode('id="'.SynthesisUi::getAnchor($eCriterion).'"', $html)[1] ?? '')[0];

			preg_match_all('/<td class="util-list-subject">([^<]*)<\/td><td data-label="[^"]*">(.*?)<\/td><td data-label="[^"]*">(.*?)<\/td>/s', $section, $rows, PREG_SET_ORDER);

			foreach($rows as [, $variety, $answer, $value]) {
				$cells[$name][html_entity_decode($variety)] = [trim(html_entity_decode(strip_tags($answer))), trim(html_entity_decode(strip_tags($value)))];
			}

		}

		$this->assertEquals($cCriterion->count(), count($cells), 'chaque critère a sa section');

		return $cells;

	}

	/**
	 * L'ordre des variétés ne trahit pas une case masquée : la mieux notée, sous le seuil, passe à la fin. Une date
	 * se range de la plus précoce à la plus tardive.
	 */
	public function testMaskedGoesLast(): void {

		$eTrial = $this->openTrial(3, [[['type' => Criterion::DATE, 'name' => 'Première récolte'], []]]);

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 5], ['rating' => 5]]);
		$this->answer($eTrial, 'Variété B', 'overall', [['rating' => 1], ['rating' => 1], ['rating' => 1]]);
		$this->answer($eTrial, 'Variété A', 'Première récolte', [['date' => '2026-07-20'], ['date' => '2026-07-20'], ['date' => '2026-07-20']]);
		$this->answer($eTrial, 'Variété B', 'Première récolte', [['date' => '2026-07-02'], ['date' => '2026-07-02'], ['date' => '2026-07-02']]);

		$names = function(string $criterion) use($eTrial): array {
			[$cVariety, $cCriterion] = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0]));
			return array_map(fn(int $varietyId) => $cVariety[$varietyId]['name'], $cCriterion[$this->readCriterion($eTrial, $criterion)['id']]['sorted']);
		};

		$this->assertEquals(['Variété B', 'Variété A'], $names('overall'), 'la variété A, à deux fermes, passe après la B');
		$this->assertEquals(['Variété B', 'Variété A'], $names('Première récolte'), 'la date la plus précoce d\'abord');

		$this->answer($eTrial, 'Variété A', 'overall', [2 => ['rating' => 5]]);
		$this->assertEquals(['Variété A', 'Variété B'], $names('overall'), 'à trois fermes, elle passe devant');

	}

	/**
	 * La comparaison d'une ferme : un essai privé n'y dit jamais combien ont répondu, un essai publié en dit les mêmes
	 * nombres que sa page publique. La variété la mieux notée, sous le seuil, y passe à la fin.
	 */
	public function testTable(): void {

		$eTrial = $this->openTrial(4);

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 5], ['rating' => 5]]);
		$this->answer($eTrial, 'Variété B', 'overall', [['rating' => 1], ['rating' => 1], ['rating' => 1], ['rating' => 1]]);

		$read = function(\structure\Community $eCommunity) use($eTrial): array {

			if($eCommunity->empty()) {
				[$cVariety, $cCriterion] = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0]));
				$cVariety = SynthesisLib::sortVarietiesForParticipant($cVariety, $cCriterion);
			} else {
				[$cVariety, $cCriterion] = SynthesisLib::getForPublic($eTrial);
				$cVariety = SynthesisLib::sortVarieties($cVariety, $cCriterion);
			}

			$table = new SynthesisUi()->getTableForParticipant($eTrial, $cVariety, $cCriterion, $eCommunity);

			return [array_values($cVariety->getColumn('name')), str_contains($table, p("{value} réponse", "{value} réponses", 4)), (str_contains($table, ':detail') or str_contains($table, 'sort='))];

		};

		$this->assertEquals([['Variété B', 'Variété A'], FALSE, FALSE], $read(new \structure\Community()), 'essai privé : ordre après le masquage, aucun effectif, ni tri ni détail');

		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureA);
		$this->assertDecorPresent($eCommunity->notEmpty(), 'la page du groupe');
		$this->assertEquals([['Variété B', 'Variété A'], TRUE, FALSE], $read($eCommunity), 'essai publié : les nombres de la page publique, ni tri ni détail');

	}

	/**
	 * Les choix les plus cités, tous nommés à égalité, sans leur compte, que ni la valeur ni l'ordre ne disent.
	 */
	public function testChoices(): void {

		$eTrial = $this->openTrial(3, [[['type' => Criterion::CHOICE_MULTIPLE, 'name' => 'Défauts'], ['name' => ['Fente', 'Collet vert', 'Aucun']]]]);

		$eCriterion = $this->getCriterion($eTrial, 'Défauts');
		[$fente, $collet, $aucun] = $eCriterion['cCriterionChoice']->getIds();

		// Le rang d'un choix suit l'ordre où l'équipe l'a posté, pas celui de sa création.
		CriterionChoiceLib::saveForCriterion($eCriterion, CriterionChoiceLib::buildForCriterion($eCriterion, ['name' => ['Collet vert', 'Fente', 'Aucun'], 'id' => [$collet, $fente, $aucun]]));

		$this->answer($eTrial, 'Variété A', 'Défauts', [['choices' => [$fente]], ['choices' => [$fente, $collet]], ['choices' => [$collet, $aucun]]]);
		$this->answer($eTrial, 'Variété B', 'Défauts', [['choices' => [$aucun]], ['choices' => [$aucun]]]);

		$cell = $this->read($eTrial, 'Variété A', 'Défauts');

		$this->assertEquals([[$collet, $fente], NULL], [$cell['choices'], $cell['value']], 'deux choix à égalité, sans leur compte, dans l\'ordre du critère et non des réponses ni de la création');
		$this->assertEquals([], $this->read($eTrial, 'Variété B', 'Défauts')['choices'], 'à deux fermes, aucun choix');

		$this->answer($eTrial, 'Variété B', 'Défauts', [2 => ['choices' => [$aucun]]]);

		[$cVariety, $cCriterion] = SynthesisLib::getForParticipant($this->getParticipant($eTrial, $this->users[0]));

		$this->assertEquals([$aucun], $this->read($eTrial, 'Variété B', 'Défauts')['choices'], 'le témoin : la B a un choix cité trois fois');
		$this->assertEquals($cVariety->getIds(), $cCriterion[$this->getCriterion($eTrial, 'Défauts')['id']]['sorted'], 'les variétés gardent l\'ordre de l\'essai');

	}

	/**
	 * Une ferme qui quitte l'essai emporte sa réponse : la case qui retombe à deux se masque.
	 */
	public function testLeavingClosesTheAverage(): void {

		$eTrial = $this->openTrial(3);
		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3], ['rating' => 4]]);
		$this->close($eTrial);

		$this->assertEquals(3.0, $this->readValue($eTrial), 'le témoin : trois fermes');

		ParticipantLib::delete($this->getParticipant($eTrial, $this->users[2]));

		$this->assertEquals(NULL, $this->readValue($eTrial), 'il en reste deux');

	}

	/**
	 * Les moyennes s'ouvrent à la clôture d'un essai, publié ou non, à qui a commencé sa saisie, même vide.
	 */
	public function testStates(): void {

		$eTrial = $this->openTrial(2);

		// Sans saisie commencée : l'invitation est restée sans réponse.
		$this->assertTrue($this->invite($eTrial, [$this->users[2]])->ok(), 'une troisième invitée');

		$read = function() use($eTrial): array {

			$accepted = [];

			foreach([0, 2] as $position) {
				$this->setUser($this->users[$position]);
				$accepted[] = $this->getParticipant($eTrial, $this->users[$position])->assertResults();
			}

			$this->setUser($this->eUserStaff);

			return $accepted;

		};

		$this->assertEquals([FALSE, FALSE], $read(), 'pendant l\'essai, personne');

		$this->close($eTrial);
		$this->assertEquals([TRUE, FALSE], $read(), 'clôturé, qui a commencé sa saisie');
		$this->assertFalse($this->getParticipant($eTrial, $this->users[0])->assertResults(), 'la ligne d\'un autre ne s\'ouvre pas à l\'équipe');

		TrialLib::reopen(TrialLib::getById($eTrial['id']));
		$this->assertEquals([FALSE, FALSE], $read(), 'rouvert, personne');

		// La case cochée, puis une clôture : l'essai est publié.
		$eTrialPublic = TrialLib::getById($eTrial['id']);
		$eTrialPublic['public'] = TRUE;
		TrialLib::update($eTrialPublic, ['public']);

		$this->close($eTrial);
		$this->assertTrue(TrialLib::getById($eTrial['id'])->acceptPublicRead(), 'le témoin : l\'essai est publié');
		$this->assertEquals([TRUE, FALSE], $read(), 'publié, qui a commencé sa saisie');

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);
		$this->assertEquals([FALSE, FALSE], $read(), 'essais éteints, personne');

	}

	/**
	 * Un compte sorti du groupe garde sa saisie et ne lit plus les moyennes, qui se lisent entre membres.
	 */
	public function testLeftGroup(): void {

		$eTrial = $this->openTrial(1);
		$this->close($eTrial);

		$this->setUser($this->users[0]);
		$this->assertTrue($this->getParticipant($eTrial, $this->users[0])->assertResults(), 'le témoin : membre, il les lit');

		\structure\MemberLib::deleteInternal(\structure\MemberLib::getByUserAndStructure($this->users[0], $this->eStructureA));

		$this->setUser($this->users[0]);
		$eParticipant = $this->getParticipant($eTrial, $this->users[0]);
		$this->assertEquals([FALSE, TRUE], [$eParticipant->assertResults(), $eParticipant->assertEntry()], 'sorti du groupe, sa saisie seule');

	}

}
?>
