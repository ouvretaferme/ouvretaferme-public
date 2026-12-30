<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Ce que tout visiteur lit d'un essai publié : une case où moins de trois fermes ont répondu ne dit que ses effectifs, et
 * rien d'autre sur la page, ni l'axe ni l'ordre des variétés, ne dépend de ses réponses. Au seuil, la case est celle de
 * l'équipe. Une remarque et une photo ne sortent jamais du groupe. Joué par la route publique, sans compte, sur un essai
 * clôturé et sur un essai rouvert depuis sa publication.
 *
 * Lancement : dev/test package=trial file=PublicResults
 */
class PublicResultsTest extends ResultsDecorTest {

	use \structure\PageReplayFixture;

	const CRITERIA = [
		[['type' => Criterion::SYMPTOM, 'name' => 'Mildiou'], []],
		[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
		[['type' => Criterion::DATE, 'name' => 'Première récolte'], []],
		[['type' => Criterion::BOOLEAN, 'name' => 'À recultiver'], []],
		[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Couleur'], ['name' => ['Rouge vif', 'Orange pâle']]],
	];

	/** Un essai se publie à sa clôture, et le reste rouvert (`Trial::acceptPublicRead()`). */
	private function publish(Trial $eTrial, bool $reopen): void {

		$this->close($eTrial);

		$fw = new \FailWatch();

		$eTrial = TrialLib::getById($eTrial['id']);
		$eTrial->build(['public'], ['public' => 1]);
		TrialLib::update($eTrial, ['public']);

		if($reopen) {
			TrialLib::reopen(TrialLib::getById($eTrial['id']));
		}

		$this->assertTrue($fw->ok(), 'essai publié, lu : '.json_encode($fw->get()));

	}

	/**
	 * Le contenu de la page publique, comme `public.v.php` le rend de ce que la route a préparé pour un visiteur sans compte.
	 */
	private function render(Trial $eTrial): string {

		$data = new \stdClass();
		$action = $this->replayPage('/reseau/'.\structure\CommunityLib::getByStructure($this->eStructureA)['fqn'].'/essais/'.$eTrial['id'], NULL, 'GET', new \user\User(), [], data: $data);

		if($this->assertTrue($action instanceof \ViewAction and isset($data->cFunder), 'la page publique s\'ouvre, lu : '.$this->describeThrown($action)) === FALSE) {
			return '';
		}

		return new SynthesisUi(public: TRUE)->getPublic($data->eTrial, $data->cVariety, $data->cVarietySorted, $data->cCriterion, $data->cParticipant, $data->cFunder);

	}

	/** Les variétés du tableau, une par colonne, dans l'ordre de la page. */
	private function readColumns(string $html): array {

		$cells = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR)->querySelectorAll('#trial-criterion-synthesis thead th');

		return array_slice(array_map(fn(\Dom\Element $cell) => trim($cell->textContent), iterator_to_array($cells, FALSE)), 1);

	}

	/** Les variétés d'une section, dans l'ordre de la page, avec le texte de leur valeur et de leurs répondants. */
	private function readSection(string $html, Criterion $eCriterion): array {

		$cells = [];

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);

		foreach($document->querySelectorAll('#'.SynthesisUi::getAnchor($eCriterion).' .util-table-row') as $row) {
			[$variety, $value, $chart, $headcount] = iterator_to_array($row->children, FALSE);
			$cells[trim($variety->textContent)] = [trim($value->textContent), $chart->childElementCount > 0 or trim($chart->textContent) !== '', $headcount->querySelector('b')->textContent];
		}

		return $cells;

	}

	/** La saisie des comptes de `$positions` sur une variété, la même pour chacun, dans tous les types de critère. */
	private function answerAll(Trial $eTrial, string $variety, array $positions, int $rating, string $number, string $date, int $boolean, int $choice): void {

		$choices = $this->getCriterion($eTrial, 'Couleur')['cCriterionChoice']->getIds();

		$this->answer($eTrial, $variety, 'overall', array_fill_keys($positions, ['rating' => $rating]));
		$this->answer($eTrial, $variety, 'Mildiou', array_fill_keys($positions, ['rating' => $rating]));
		$this->answer($eTrial, $variety, 'Poids moyen', array_fill_keys($positions, ['number' => $number]));
		$this->answer($eTrial, $variety, 'Première récolte', array_fill_keys($positions, ['date' => $date]));
		$this->answer($eTrial, $variety, 'À recultiver', array_fill_keys($positions, ['boolean' => (string)$boolean]));
		$this->answer($eTrial, $variety, 'Couleur', array_fill_keys($positions, ['choices' => [$choices[$choice]]]));

	}

	/**
	 * Les réponses de deux variétés à deux fermes changent toutes, leur ordre et la plus haute compris : la page ne change
	 * pas d'un caractère. Une valeur, un point, une graduation de l'axe ou un rang qui suivrait une réponse masquée la
	 * ferait changer.
	 */
	public function testMaskedAnswersChangeNothing(): void {

		$eTrial = $this->openTrial(3, self::CRITERIA, ['Variété A', 'Variété B', 'Variété C']);
		$this->publish($eTrial, reopen: TRUE);

		$this->answerAll($eTrial, 'Variété A', [0, 1, 2], 3, '100', '2026-07-08', 1, 0);
		$this->answerAll($eTrial, 'Variété B', [0, 1], 5, '4321', '2026-07-02', 1, 0);
		$this->answerAll($eTrial, 'Variété C', [0, 1], 1, '12', '2026-07-20', 0, 1);

		$html = $this->render($eTrial);
		$masked = s("Moins de {value} fermes", 3);

		$this->assertEquals(['Variété A', 'Variété B', 'Variété C'], $this->readColumns($html), 'au tableau, la variété ouverte d\'abord, les masquées dans l\'ordre de l\'essai');

		foreach(['overall', 'Mildiou', 'Poids moyen', 'Première récolte', 'À recultiver', 'Couleur'] as $name) {

			$cells = $this->readSection($html, $this->readCriterion($eTrial, $name));

			$this->assertEquals(['Variété A', 'Variété B', 'Variété C'], array_keys($cells), $name.' : la variété ouverte d\'abord, les masquées dans l\'ordre de l\'essai');
			$this->assertEquals([[$masked, FALSE, s("{answered} sur {total}", ['answered' => 2, 'total' => 3])]], array_unique([$cells['Variété B'], $cells['Variété C']], SORT_REGULAR), $name.' : à deux fermes, les effectifs seuls');
			$this->assertTrue($cells['Variété A'][0] !== $masked and $cells['Variété A'][1], $name.' : à trois, la valeur et son graphique');

		}

		$this->answerAll($eTrial, 'Variété B', [0, 1], 1, '12', '2026-07-20', 0, 1);
		$this->answerAll($eTrial, 'Variété C', [0, 1], 4, '250', '2026-07-02', 1, 0);

		$this->assertTrue($this->render($eTrial) === $html, 'les réponses des deux variétés changées, la page est la même');

		// Le témoin : l'équipe lit ces réponses, et la troisième ferme les ouvre à tous, l'essai étant rouvert
		$cCriterionTeam = SynthesisLib::getByTrial($eTrial)[1];
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');

		$this->assertEquals(250.0, $cCriterionTeam[$eCriterion['id']]['results'][$this->getVariety($eTrial, 'Variété C')['id']]['value'], 'l\'équipe lit la moyenne à deux fermes');

		$this->answer($eTrial, 'Variété C', 'Poids moyen', [2 => ['number' => '250']]);

		$cells = $this->readSection($this->render($eTrial), $eCriterion);
		$this->assertEquals(['Variété C', 'Variété A', 'Variété B'], array_keys($cells), 'à la troisième ferme, elle passe en tête');
		$this->assertTrue($cells['Variété C'][1], 'avec ses points');

		$this->assertEquals(['Variété A', 'Variété B', 'Variété C'], $this->readColumns($this->render($eTrial)), 'le tableau suit la note globale, encore masquée');

		$this->answer($eTrial, 'Variété C', 'overall', [2 => ['rating' => 4]]);

		$this->assertEquals(['Variété C', 'Variété A', 'Variété B'], $this->readColumns($this->render($eTrial)), 'à la troisième note, la mieux notée passe à gauche');

	}

	/**
	 * Une remarque et une photo restent au groupe, même données par trois fermes : ni leur critère ni leur contenu ne sortent.
	 */
	public function testFreeAnswersStayInTheGroup(): void {

		$eTrial = $this->openTrial(3, [
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []],
			[['type' => Criterion::TEXT, 'name' => 'Observations'], []],
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
		]);

		$this->publish($eTrial, reopen: TRUE);

		$remark = 'Fendue chez Marcel après la grêle';

		$this->answer($eTrial, 'Variété A', 'Poids moyen', array_fill(0, 3, ['number' => '100']));
		$this->answer($eTrial, 'Variété A', 'Observations', array_fill(0, 3, ['text' => $remark]));

		foreach([0, 1, 2] as $position) {

			$this->setUser($this->users[$position]);

			$hash = $this->createMedia();
			$fw = $this->createPhoto($this->getParticipant($eTrial, $this->users[$position]), $this->getVariety($eTrial, 'Variété A'), $this->getCriterion($eTrial, 'Aspect'), $hash);

			$this->assertTrue($fw->ok(), 'photo du compte '.$position.' déposée, lu : '.json_encode($fw->get()));

		}

		$this->setUser($this->eUserStaff);

		// Les trois critères, puis la remarque et le fichier de la dernière photo
		$find = fn(string $html) => [
			...array_map(fn(string $name) => str_contains($html, 'id="'.SynthesisUi::getAnchor($this->getCriterion($eTrial, $name)).'"'), ['Poids moyen', 'Observations', 'Aspect']),
			str_contains($html, encode($remark)),
			str_contains($html, $hash),
		];

		// Le témoin : la page de l'équipe porte tout
		$eTrial = TrialLib::getById($eTrial['id']);

		[$cVariety, $cCriterion, $cParticipant] = SynthesisLib::getByTrial($eTrial);

		foreach($cCriterion as $eCriterion) {
			$eCriterion['search'] = SynthesisLib::getSearch($eCriterion, NULL);
			$eCriterion['sorted'] = SynthesisLib::sort($eCriterion, $cVariety, $eCriterion['search']);
		}

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE, TRUE], $find(new SynthesisUi()->getByCriterion($eTrial, $cVariety, $cCriterion, $cParticipant)), 'l\'équipe lit le poids, la remarque et la photo');
		$this->assertEquals([TRUE, FALSE, FALSE, FALSE, FALSE], $find($this->render($eTrial)), 'le public ne lit que le poids');

	}

	/**
	 * Trois comptes dont deux associés valent deux fermes.
	 */
	public function testAssociatesCountForOneFarm(): void {

		$this->giveFarms([[\structure\FixtureLib::F1], [\structure\FixtureLib::F1], [\structure\FixtureLib::F2]]);

		$eTrial = $this->openTrial(4);
		$this->publish($eTrial, reopen: TRUE);

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 5], ['rating' => 5], ['rating' => 5]]);
		$this->answer($eTrial, 'Variété B', 'overall', [['rating' => 2], ['rating' => 3], ['rating' => 5], ['rating' => 5]]);

		$html = $this->render($eTrial);
		$cells = $this->readSection($html, $this->getOverall($eTrial));

		$this->assertEquals([s("Moins de {value} fermes", 3), FALSE, s("{answered} sur {total}", ['answered' => 3, 'total' => 4])], $cells['Variété A'], 'trois réponses de deux fermes');
		$this->assertTrue($cells['Variété B'][1], 'et la quatrième, d\'une troisième ferme, ouvre la case');
		$this->assertEquals(['Variété B', 'Variété A'], $this->readColumns($html), 'la mieux notée, masquée, ne passe pas à gauche : son rang dirait sa note');

	}

	/**
	 * Un essai clôturé dont chaque case réunit trois fermes : la page est celle de l'agrégat de l'équipe, au caractère près.
	 */
	public function testReachedFloorShowsEverything(): void {

		$eTrial = $this->openTrial(3, self::CRITERIA);

		$this->answerAll($eTrial, 'Variété A', [0, 1, 2], 3, '100', '2026-07-08', 1, 0);
		$this->answerAll($eTrial, 'Variété B', [0], 5, '4321', '2026-07-02', 1, 0);
		$this->answerAll($eTrial, 'Variété B', [1, 2], 1, '12', '2026-07-20', 0, 1);

		$this->publish($eTrial, reopen: FALSE);

		$eTrial = TrialLib::getById($eTrial['id']);

		[$cVariety, $cCriterion, $cParticipant] = SynthesisLib::getByTrial($eTrial);

		foreach($cCriterion as $eCriterion) {
			$eCriterion['search'] = SynthesisLib::getSearch($eCriterion, NULL);
			$eCriterion['sorted'] = SynthesisLib::sort($eCriterion, $cVariety, $eCriterion['search']);
		}

		$html = $this->render($eTrial);

		$this->assertFalse(str_contains($html, s("Moins de {value} fermes", 3)), 'aucune case masquée');

		$find = fn(string $html): array => [str_contains($html, s("Réponses reçues")), str_contains($html, 'href="'.SynthesisUi::urlDetail($eTrial, $cVariety->first(), $cCriterion->first()).'"')];

		$this->assertEquals([TRUE, TRUE], $find(new SynthesisUi()->getTable($eTrial, $cVariety, $cCriterion, SynthesisLib::getSearchTable($cVariety, NULL), $cCriterion->getIds())), 'l\'équipe suit les saisies et ouvre une case');
		$this->assertEquals([FALSE, FALSE], $find($html), 'le public ne lit ni les réponses reçues ni le détail d\'une case');
		$this->assertTrue($html === new SynthesisUi(public: TRUE)->getPublic($eTrial, $cVariety, SynthesisLib::sortVarieties($cVariety, $cCriterion), $cCriterion, $cParticipant, new \Collection()), 'rien ne manque à la page');

	}

	/**
	 * Aucune case au seuil : la Présentation reste, et une phrase tient lieu du tableau et de tous les critères. Une variété
	 * sans aucune réponse, sur un essai qui a une case ouverte, garde son tiret.
	 */
	public function testNothingToShow(): void {

		$eTrial = $this->openTrial(3, self::CRITERIA);
		$this->publish($eTrial, reopen: TRUE);

		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 2], ['rating' => 3]]);

		// Les critères que l'espèce apporte s'ajoutent à ceux du cas
		$criteria = CriterionLib::getByTrial($eTrial)->count();

		$read = function() use($eTrial): array {
			$html = $this->render($eTrial);
			return [
				str_contains($html, 'id="trial-criterion-presentation"'),
				str_contains($html, 'id="trial-criterion-synthesis"'),
				str_contains($html, s("Moins de {value} fermes ont répondu pour chacune des variétés.", 3)),
				substr_count($html, 'href="#trial-criterion-'),
				substr_count($html, 'trial-results-chart'),
			];
		};

		$this->assertEquals([TRUE, FALSE, TRUE, 1, 0], $read(), 'une ancre, une phrase, ni tableau ni critère');

		$this->answer($eTrial, 'Variété A', 'overall', [2 => ['rating' => 5]]);

		$this->assertEquals([TRUE, TRUE, FALSE, 2 + 2 * $criteria, $criteria], $read(), 'une case ouverte : le tableau et tous les critères, que le menu et le tableau désignent chacun');
		$this->assertEquals([strip_tags(\util\TextUi::none()), FALSE, s("{answered} sur {total}", ['answered' => 0, 'total' => 3])], $this->readSection($this->render($eTrial), $this->getOverall($eTrial))['Variété B'], 'aucune réponse n\'est pas une case sous le seuil');

	}

}
?>
