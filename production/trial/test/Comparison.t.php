<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La Comparaison, que l'équipe lit en ouvrant l'essai : l'ordre des variétés, que seules trois réponses changent, les choix
 * cités autant l'un que l'autre, l'avancement des saisies, le même sur les trois vues, les adresses qui mènent d'une
 * vue à l'autre, l'ancienne comprise, et ce qu'une section garde au téléphone. Joué par les routes, sous le compte de
 * l'équipe.
 *
 * Lancement : dev/test package=trial file=Comparison
 */
class ComparisonTest extends ResultsDecorTest {

	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	/** Ce que la page prépare pour l'équipe, à l'adresse d'une vue de l'essai. */
	private function open(Trial $eTrial, string $view, array $input = []): \stdClass {

		$data = new \stdClass();
		$action = $this->replayPage(TrialUi::url($eTrial, $view), NULL, 'GET', $this->eUserStaff, $input, data: $data);

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception($view.' ne s\'ouvre pas, lu : '.$this->describeThrown($action));
		}

		$this->setUser($this->eUserStaff);

		return $data;

	}

	/** Ce que la vue rend de ce que la page a préparé. */
	private function render(\stdClass $data): \Dom\HTMLDocument {

		$ui = new SynthesisUi();

		$html = match($data->tab) {
			'synthesis' => $ui->getTable($data->eTrial, $data->cVarietySorted, $data->cCriterion, $data->search, $data->sorted),
			'byCriterion' => $ui->getByCriterion($data->eTrial, $data->cVariety, $data->cCriterion, $data->cParticipant),
			'byParticipant' => $ui->getByParticipant($data->eTrial, $data->cVariety, $data->cCriterion, $data->cParticipant),
		};

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);

	}

	private function getNames(Trial $eTrial, array $varietyIds): array {

		$names = VarietyLib::getByTrial($eTrial)->getColumn('name', 'id');

		return array_map(fn(int $varietyId) => $names[$varietyId], $varietyIds);

	}

	/**
	 * À gauche la mieux notée, puis celles que moins de trois participants ont notées, dans l'ordre de l'essai : la plus haute
	 * note du cas n'en a que deux. Une section garde son tri, où celles-là suivent les autres dans les deux sens. L'export
	 * garde l'ordre de l'essai.
	 */
	public function testVarietyOrder(): void {

		$eTrial = $this->openTrial(3, varieties: ['Variété A', 'Variété B', 'Variété C', 'Variété D']);

		foreach(['Variété A' => [2, 2, 2], 'Variété B' => [1, 1], 'Variété C' => [4, 4, 4], 'Variété D' => [5, 5]] as $variety => $ratings) {
			$this->answer($eTrial, $variety, 'overall', array_map(fn(int $rating) => ['rating' => $rating], $ratings));
		}

		$this->assertEquals(['Variété C', 'Variété A', 'Variété B', 'Variété D'], $this->getNames($eTrial, $this->open($eTrial, 'synthesis')->cVarietySorted->getIds()), 'les colonnes du tableau');

		$overallId = $this->getOverall($eTrial)['id'];

		foreach([
			'value-' => ['Variété C', 'Variété A', 'Variété D', 'Variété B'],
			'value' => ['Variété A', 'Variété C', 'Variété B', 'Variété D'],
			'answered' => ['Variété B', 'Variété D', 'Variété A', 'Variété C'],
		] as $sort => $expected) {
			$sorted = $this->open($eTrial, 'byCriterion', ['criterion' => (string)$overallId, 'sort' => $sort])->cCriterion[$overallId]['sorted'];
			$this->assertEquals($expected, $this->getNames($eTrial, $sorted), 'la section triée par '.$sort);
		}

		$lines = array_slice(new SynthesisUi()->getExport(SynthesisLib::getExport($eTrial)), 1);

		$this->assertEquals(['Variété A', 'Variété B', 'Variété C', 'Variété D'], array_values(array_unique(array_column($lines, 0))), 'l\'export');

	}

	/** Deux choix cités autant l'un que l'autre se lisent tous les deux, avec le nombre de réponses, que la note globale nomme. */
	public function testCells(): void {

		$eTrial = $this->openTrial(3, [[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Couleur'], ['name' => ['Rouge vif', 'Orange pâle', 'Verte']]]]);

		[$red, $orange, $green] = $this->getCriterion($eTrial, 'Couleur')['cCriterionChoice']->getIds();

		$this->answer($eTrial, 'Variété A', 'Couleur', [['choices' => [$red]], ['choices' => [$orange]]]);
		$this->answer($eTrial, 'Variété B', 'Couleur', [['choices' => [$green]], ['choices' => [$orange]], ['choices' => [$green]]]);
		$this->answer($eTrial, 'Variété A', 'overall', [['rating' => 4], ['rating' => 2]]);

		$data = $this->open($eTrial, 'synthesis');
		$document = $this->render($data);

		$read = fn(string $criterion): array => array_map(
			fn(\Dom\Element $cell) => trim($cell->textContent),
			array_slice(iterator_to_array($document->querySelectorAll('tbody tr')[array_search($this->readCriterion($eTrial, $criterion)['id'], $data->sorted, TRUE)]->querySelectorAll('td'), FALSE), 1)
		);

		$this->assertEquals(['Rouge vif, Orange pâle (2)', 'Verte (3)'], $read('Couleur'), 'les choix à égalité tous les deux, avec le nombre de réponses');

		[$rated, $unrated] = $read('overall');

		$this->assertTrue(str_ends_with($rated, p("{value} réponse", "{value} réponses", 2)), 'une note dit aussi combien l\'ont donnée, lu : '.$rated);
		$this->assertEquals(0, preg_match('/\d/', $unrated), 'une case sans réponse ne compte rien, lu : '.$unrated);

		// Le gris d'une annotation ne se lit plus sur la teinte : le nombre de réponses y prend l'encre du texte.
		$this->assertEquals([1, 0], [count($document->querySelectorAll('.util-heat .util-annotation.color-text')), count($document->querySelectorAll('.util-heat .util-annotation:not(.color-text)'))], 'le nombre de réponses se lit sur la teinte');

	}

	/**
	 * Au téléphone, chaque rang d'une section garde sa valeur et ses répondants, que l'en-tête nomme une fois pour tous, et
	 * mène au détail de sa case. L'équipe trie par cet en-tête ; un visiteur y lit les mêmes noms, sans tri ni détail.
	 */
	public function testSectionOnPhone(): void {

		$eTrial = $this->openTrial(3, [[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Couleur'], ['name' => ['Rouge vif', 'Orange pâle']]]]);

		$redId = $this->getCriterion($eTrial, 'Couleur')['cCriterionChoice']->getIds()[0];

		foreach(['Variété A', 'Variété B'] as $variety) {
			$this->answer($eTrial, $variety, 'overall', [['rating' => 4], ['rating' => 4], ['rating' => 4]]);
			$this->answer($eTrial, $variety, 'Couleur', [['choices' => [$redId]], ['choices' => [$redId]], ['choices' => [$redId]]]);
		}

		$data = $this->open($eTrial, 'byCriterion');

		// Le graphique d'un choix nomme aussi le choix : sa valeur se lit donc deux fois, celle d'une note une seule.
		foreach(['overall' => [s("Moyenne"), \util\TextUi::number(4, 1), 1], 'Couleur' => [s("Le plus cité"), 'Rouge vif', 2]] as $name => [$valueHead, $value, $valueNumber]) {

			$eCriterion = $this->readCriterion($eTrial, $name);

			foreach([TRUE, FALSE] as $public) {

				$html = new SynthesisUi(public: $public)->getByCriterion($data->eTrial, $data->cVariety, $data->cCriterion, $data->cParticipant);
				$document = $this->getPhoneDocument($this->getServedDocument($html)->getElementById(SynthesisUi::getAnchor($eCriterion))->innerHTML);
				$reader = $name.', '.($public ? 'visiteur' : 'équipe');

				$head = $this->getPhoneText($document->querySelector('.util-table-head'));

				$this->assertEquals([1, 1, 1], array_map(fn(string $label) => substr_count($head, $label), [s("Variété"), $valueHead, s("Répondants")]), $reader.' : l\'en-tête nomme chaque valeur une fois, lu : '.$head);
				$this->assertEquals($public ? [] : [s("Variété") => 'variety', $valueHead => 'value', s("Répondants") => 'answered'], $this->getPhoneSorts($document), $reader.' : les tris');

				$rows = iterator_to_array($document->querySelectorAll('.util-table-row'), FALSE);

				$this->assertEquals(2, count($rows), $reader.' : un rang par variété');

				foreach($rows as $row) {

					$text = $this->getPhoneText($row);

					$this->assertEquals([1, 1], [substr_count($text, 'Variété'), substr_count($text, s("{answered} sur {total}", ['answered' => 3, 'total' => 3]))], $reader.' : le nom et les répondants, lu : '.$text);
					$this->assertEquals($valueNumber, substr_count($text, $value), $reader.' : la valeur, lu : '.$text);
					$this->assertEquals($public === FALSE, $row->hasAttribute('href'), $reader.' : le détail de la case');

				}

			}

		}

	}

	/** Sur l'axe d'un nombre, le point qui dit combien de réponses sont égales se pose après les autres, qui le couvriraient. */
	public function testEqualAnswersStayReadable(): void {

		$eTrial = $this->openTrial(3, [[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g'], []]]);

		$this->answer($eTrial, 'Variété A', 'Poids moyen', [['number' => 100], ['number' => 100], ['number' => 101]]);

		$data = $this->open($eTrial, 'byCriterion');

		$html = new SynthesisUi(public: TRUE)->getByCriterion($data->eTrial, $data->cVariety, $data->cCriterion, $data->cParticipant);
		$dots = $this->getServedDocument($html)->querySelectorAll('#'.SynthesisUi::getAnchor($this->readCriterion($eTrial, 'Poids moyen')).' .util-table-row .util-rail-dot');

		$this->assertEquals(['', '2'], array_map(fn(\Dom\Element $dot) => $dot->textContent, iterator_to_array($dots, FALSE)));

	}

	/** Le nom d'un critère mène du tableau à sa section, dans l'autre vue. */
	public function testCriterionLeadsToItsSection(): void {

		$eTrial = $this->openTrial(1);

		$links = $this->render($this->open($eTrial, 'synthesis'))->querySelectorAll('tbody td:first-child a');
		$documentCriterion = $this->render($this->open($eTrial, 'byCriterion'));

		$this->assertEquals(CriterionLib::getByTrial($eTrial)->count(), count($links), 'un lien par critère');

		foreach($links as $link) {

			[$url, $anchor] = explode('#', $link->getAttribute('href'));

			$this->assertEquals(TrialUi::url($eTrial, 'byCriterion'), $url, 'le lien d\'un critère ouvre l\'autre vue');
			$this->assertTrue($documentCriterion->getElementById($anchor) !== NULL, trim($link->textContent).' a sa section, '.$anchor);

		}

	}

	/** Quatre participants, une saisie terminée, deux commencées, une pas ouverte : les trois vues disent la même chose. */
	public function testProgress(): void {

		$eTrial = $this->openTrial(3);

		$this->assertTrue($this->invite($eTrial, [$this->users[3]])->ok(), 'un quatrième invité');
		ParticipantLib::finish($this->getParticipant($eTrial, $this->users[0]));

		$read = function(string $view) use($eTrial): array {

			$figures = $this->render($this->open($eTrial, $view))->querySelectorAll('.util-figures-line-item');

			return array_map(fn(\Dom\Element $figure) => [
				trim($figure->querySelector('.util-figure-value')->textContent),
				$figure->getAttribute('href'),
			], iterator_to_array($figures, FALSE));

		};

		$url = TrialUi::url($eTrial, 'participants');
		$expected = [[s("{finished} sur {total}", ['finished' => 1, 'total' => 4]), $url], ['2', $url], ['1', $url]];

		foreach(['synthesis', 'byCriterion', 'byParticipant'] as $view) {
			$this->assertEquals($expected, $read($view), $view);
		}

	}

	/** L'adresse que le tableau avait avant d'ouvrir l'essai y mène encore, avec son tri. */
	public function testOldAddress(): void {

		$eTrial = $this->openTrial(1);

		$action = $this->replayPage(TrialUi::url($eTrial).'/tableau', NULL, 'GET', $this->eUserStaff, []);

		if($this->assertTrue($action instanceof \PermanentRedirectAction, 'l\'ancienne adresse renvoie, lu : '.$this->describeThrown($action)) === FALSE) {
			return;
		}

		$this->assertEquals(TrialUi::url($eTrial).LIME_REQUEST_ARGS, new \ReflectionProperty(\PermanentRedirectAction::class, 'url')->getValue($action), 'vers l\'essai, avec le tri demandé');

	}

	/** Le tri d'une section, gardé dans une adresse d'avant, ouvre le tableau dans l'ordre des critères. */
	public function testSortOfASection(): void {

		$eTrial = $this->openTrial(1);

		$data = $this->open($eTrial, 'synthesis', ['criterion' => (string)$this->getOverall($eTrial)['id'], 'sort' => 'value']);

		$this->assertEquals('synthesis', $data->tab, 'le tableau s\'ouvre');
		$this->assertEquals('criterion', $data->search->getSort(), 'sans garder le tri de la section');
		$this->assertEquals(CriterionLib::getByTrial($eTrial)->getIds(), $data->sorted, 'les critères dans l\'ordre de l\'essai');

	}

}
?>
