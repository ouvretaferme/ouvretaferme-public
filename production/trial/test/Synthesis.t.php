<?php
namespace trial;

/**
 * La synthèse d'un essai : l'agrégat de chaque type, les effectifs, la variété non cultivée, la case
 * vide qui n'est jamais un zéro, les réponses reçues de ceux qui cultivent, les tris, le détail d'une
 * case, l'export, et les observations rangées par participant, que seule l'équipe ouvre.
 *
 * Lancement : dev/test package=trial file=Synthesis
 */
class SynthesisTest extends SaisieDecorTest {

	private Trial $eTrial;
	private Participant $eParticipantMember;
	private Participant $eParticipantStaff;
	private Variety $eVarietyA;
	private Variety $eVarietyB;

	public function setUp(): void {

		parent::setUp();

		$this->eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasNote' => 1], []],
			[['type' => Criterion::YIELD, 'name' => 'Rendement mesuré', 'yieldBasis' => Criterion::PLANT], []],
			[['type' => Criterion::DATE, 'name' => 'Première récolte'], []],
			[['type' => Criterion::CHOICE_MULTIPLE, 'name' => 'Défauts'], ['name' => ['Fente', 'Collet vert', 'Aucun']]],
			[['type' => Criterion::BOOLEAN, 'name' => 'Résistance'], []],
			[['type' => Criterion::TEXT, 'name' => 'Observations'], []],
			[['type' => Criterion::PHOTO, 'name' => 'Aspect'], []],
			[['type' => Criterion::SYMPTOM, 'name' => 'Tavelure'], []],
		]);

		$this->eParticipantMember = $this->getParticipant($this->eTrial, $this->eUserMember);
		$this->eParticipantStaff = $this->getParticipant($this->eTrial, $this->eUserStaff);

		foreach([$this->eParticipantMember, $this->eParticipantStaff] as $eParticipant) {
			ParticipantLib::start($eParticipant);
		}

		$this->eParticipantMember = $this->getParticipant($this->eTrial, $this->eUserMember);
		$this->eParticipantStaff = $this->getParticipant($this->eTrial, $this->eUserStaff);

		$this->eVarietyA = $this->getVariety($this->eTrial, 'Variété A');
		$this->eVarietyB = $this->getVariety($this->eTrial, 'Variété B');

	}

	private function saveOne(Participant $eParticipant, Variety $eVariety, string $name, array $input): void {

		$eCriterion = ($name === 'overall') ? $this->getOverall($this->eTrial) : $this->getCriterion($this->eTrial, $name);

		$values = [];
		foreach($input as $property => $value) {
			$values[$property] = [Value::getIndex($eVariety, $eCriterion) => $value];
		}

		$this->setUser($eParticipant['user']);
		$fw = $this->save($eParticipant, $eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), $values);
		$this->setUser($this->eUserStaff);

		$this->assertTrue($fw->ok(), $name.' saisi, lu : '.json_encode($fw->get()));

	}

	private function result(\Collection $cCriterion, string $name, Variety $eVariety): array {

		$eCriterion = ($name === 'overall') ?
			$cCriterion->find(fn(Criterion $e) => $e['overall'])->first() :
			$cCriterion->find(fn(Criterion $e) => $e['name'] === $name)->first();

		return $eCriterion['results'][$eVariety['id']];

	}

	public function testTypes(): void {

		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'overall', ['rating' => 5]);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'overall', ['rating' => 2]);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Poids moyen', ['number' => '-10']);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'Poids moyen', ['number' => '30']);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Rendement mesuré', ['weight' => '12', 'quantity' => '4']);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Première récolte', ['date' => '2026-07-20']);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'Première récolte', ['date' => '2026-07-02']);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Résistance', ['boolean' => '1']);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'Résistance', ['boolean' => '0']);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Observations', ['text' => 'Belle tenue']);

		$eCriterionDefect = $this->getCriterion($this->eTrial, 'Défauts');
		[$fente, $collet] = $eCriterionDefect['cCriterionChoice']->getIds();
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Défauts', ['choices' => [$fente, $collet]]);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'Défauts', ['choices' => [$collet]]);

		[$cVariety, $cCriterion, $cParticipant] = SynthesisLib::getByTrial(TrialLib::getById($this->eTrial['id']));

		$this->assertEquals(2, $cVariety->count());
		$this->assertEquals(2, $cParticipant->count());

		$rating = $this->result($cCriterion, 'overall', $this->eVarietyA);
		$this->assertEquals(3.5, $rating['value'], 'la moyenne des notes');
		$this->assertEquals([1 => 0, 2 => 1, 3 => 0, 4 => 0, 5 => 1], $rating['distribution'], 'la répartition des notes');
		$this->assertEquals(2, $rating['answered']);

		$number = $this->result($cCriterion, 'Poids moyen', $this->eVarietyA);
		$this->assertEquals(10.0, $number['value'], 'la moyenne d\'un nombre, négatif compris');

		$eCriterionNumber = $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Poids moyen')->first();
		$this->assertTrue($eCriterionNumber['axis']['marks'][0] < 0, 'l\'axe descend sous zéro pour une réponse négative');

		$yield = $this->result($cCriterion, 'Rendement mesuré', $this->eVarietyA);
		$this->assertEquals(3.0, $yield['value'], 'le rendement par plant');
		$this->assertEquals(1, $yield['answered']);

		$date = $this->result($cCriterion, 'Première récolte', $this->eVarietyA);
		$this->assertEquals('2026-07-02', $date['first']);
		$this->assertEquals('2026-07-20', $date['last']);

		$boolean = $this->result($cCriterion, 'Résistance', $this->eVarietyA);
		$this->assertEquals(0.5, $boolean['value'], 'la part de oui');

		$choice = $this->result($cCriterion, 'Défauts', $this->eVarietyA);
		$this->assertEquals($collet, array_key_first($choice['choices']), 'le choix le plus cité');
		$this->assertEquals([$collet => 2, $fente => 1], $choice['choices'], 'les seuls choix cités, avec leur compte');
		$this->assertEquals(2, $choice['value']);

		$text = $this->result($cCriterion, 'Observations', $this->eVarietyA);
		$this->assertEquals(['Belle tenue'], array_values($text['texts']));

		$empty = $this->result($cCriterion, 'overall', $this->eVarietyB);
		$this->assertEquals(NULL, $empty['value'], 'une variété sans réponse n\'a pas d\'agrégat, jamais zéro');
		$this->assertEquals(0, $empty['answered']);

		$eVarietyA = $cVariety[$this->eVarietyA['id']];
		$this->assertEquals(2 * $cCriterion->count(), $eVarietyA['expected'], 'les réponses attendues : participants par critères');
		$this->assertEquals(12, $eVarietyA['given'], 'les réponses données, une par participant et par critère répondu');

	}

	public function testNotGrownAndSort(): void {

		$this->saveOne($this->eParticipantMember, $this->eVarietyB, 'overall', ['rating' => 4]);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Première récolte', ['date' => '2026-07-20']);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyB, 'Première récolte', ['date' => '2026-07-02']);

		ParticipantVarietyLib::updateNotGrown($this->eParticipantStaff, $this->eVarietyA, TRUE, FALSE);

		[$cVariety, $cCriterion] = SynthesisLib::getByTrial(TrialLib::getById($this->eTrial['id']));

		$eCriterionOverall = $cCriterion->find(fn(Criterion $e) => $e['overall'])->first();

		$this->assertEquals(1, $eCriterionOverall['results'][$this->eVarietyA['id']]['notGrown'], 'la variété non cultivée se compte');
		$this->assertEquals(0, $eCriterionOverall['results'][$this->eVarietyB['id']]['notGrown']);

		foreach(['value-', 'value'] as $sort) {
			$sorted = SynthesisLib::sort($eCriterionOverall, $cVariety, SynthesisLib::getSearch($eCriterionOverall, $sort));
			$this->assertEquals($this->eVarietyA['id'], $sorted[1], 'une variété sans réponse va à la fin, tri '.$sort);
		}

		$eCriterionDate = $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Première récolte')->first();
		$sorted = SynthesisLib::sort($eCriterionDate, $cVariety, SynthesisLib::getSearch($eCriterionDate, NULL));
		$this->assertEquals([$this->eVarietyB['id'], $this->eVarietyA['id']], $sorted, 'une date se range de la plus précoce à la plus tardive');

		$this->assertEquals('value', SynthesisLib::getSearch($eCriterionDate, 'unknown')->getSort(), 'un tri inconnu retombe sur le tri par défaut');
		$this->assertEquals('criterion', SynthesisLib::getSearchTable($cVariety, 'variety-0-')->getSort(), 'une colonne d\'une autre variété ne trie pas le tableau');

		$search = SynthesisLib::getSearchTable($cVariety, 'variety-'.$this->eVarietyB['id'].'-');
		$sorted = SynthesisLib::sortTable($cCriterion, $search);
		$this->assertEquals($eCriterionOverall['id'], $sorted[0], 'au tableau, les notes passent devant les autres critères');
		$this->assertEquals($cCriterion->count(), count($sorted), 'aucun critère ne se perd au tri');

		[$result, $rows] = SynthesisLib::getCase(TrialLib::getById($this->eTrial['id']), $this->eVarietyA, $eCriterionOverall);
		$this->assertEquals(0, $result['answered']);
		$this->assertEquals(2, count($rows), 'le détail porte chaque participant');
		$notGrown = array_values(array_filter($rows, fn(array $row) => $row['notGrown']));
		$this->assertEquals(1, count($notGrown));
		$this->assertTrue($notGrown[0]['eParticipant']->is($this->eParticipantStaff), 'la variété non cultivée se dit sur la ligne de son participant');

	}

	/**
	 * Les réponses reçues d'une variété se comptent sur ceux qui la cultivent. Une variété que tous ont dite non cultivée
	 * n'attend rien et le dit ; une que personne n'a encore ouverte attend tout, à zéro.
	 */
	public function testShareOfGrowers(): void {

		$eTrial = $this->createTrial();

		foreach(['Abandonnée', 'Partagée', 'Complète', 'Jamais ouverte'] as $name) {
			$this->createVariety($eTrial, $name);
		}

		$this->assertTrue($this->invite($eTrial, [$this->eUserMember, $this->eUserStaff])->ok());
		TrialLib::start(TrialLib::getById($eTrial['id']));

		$participants = [];

		foreach([$this->eUserMember, $this->eUserStaff] as $eUser) {
			ParticipantLib::start($this->getParticipant($eTrial, $eUser));
			$participants[] = $this->getParticipant($eTrial, $eUser);
		}

		[$eParticipantMember, $eParticipantStaff] = $participants;

		// Des notes et rien d'autre : le même nombre de critères pour chaque variété.
		$cCriterionRating = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $eCriterion) => $eCriterion['type'] === Criterion::RATING);
		$this->assertTrue($cCriterionRating->count() >= 3, 'l\'essai neuf porte au moins trois notes');

		// Deux réponses du seul qui la cultive, puis trois de deux qui la cultivent : plus de réponses, un taux plus bas.
		$this->saveRatings($eParticipantMember, $this->getVariety($eTrial, 'Partagée'), $cCriterionRating, 2);
		$this->saveRatings($eParticipantMember, $this->getVariety($eTrial, 'Complète'), $cCriterionRating, 2);
		$this->saveRatings($eParticipantStaff, $this->getVariety($eTrial, 'Complète'), $cCriterionRating, 1);

		ParticipantVarietyLib::updateNotGrown($eParticipantStaff, $this->getVariety($eTrial, 'Partagée'), TRUE, FALSE);

		foreach($participants as $eParticipant) {
			ParticipantVarietyLib::updateNotGrown($eParticipant, $this->getVariety($eTrial, 'Abandonnée'), TRUE, FALSE);
		}

		$eTrial = TrialLib::getById($eTrial['id']);
		[$cVariety, $cCriterion, $cParticipant] = SynthesisLib::getByTrial($eTrial);

		$criteria = $cCriterion->count();
		$expected = [
			'Partagée' => [2, $criteria, TRUE],
			'Complète' => [3, 2 * $criteria, TRUE],
			'Jamais ouverte' => [0, 2 * $criteria, TRUE],
			'Abandonnée' => [0, 0, FALSE],
		];

		$this->assertEquals(count($expected), $cVariety->count(), 'les quatre variétés');

		foreach($cVariety as $eVariety) {
			$this->assertEquals($expected[$eVariety['name']], [$eVariety['given'], $eVariety['expected'], $eVariety['grown']], $eVariety['name'].' : réponses données, attendues, et cultivée ou non');
		}

		// La dernière ligne du tableau, une case par variété, dans l'ordre de l'essai qu'aucune note ne change sous trois réponses
		$html = new SynthesisUi()->getTable($eTrial, SynthesisLib::sortVarieties($cVariety, $cCriterion), $cCriterion, SynthesisLib::getSearchTable($cVariety, NULL), $cCriterion->getIds());
		$rows = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR)->querySelectorAll('tbody tr');

		$this->assertEquals($criteria + 1, count($rows), 'une ligne par critère, puis les réponses reçues');

		$percent = fn(int $given, int $expected): string => s("{value} %", round($given / $expected * 100)).' '.s("({given} / {expected})", ['given' => $given, 'expected' => $expected]);

		$this->assertEquals([
			s("Réponses reçues"),
			s("Non cultivée"),
			$percent(2, $criteria),
			$percent(3, 2 * $criteria),
			$percent(0, 2 * $criteria),
		], array_map(fn(\Dom\Element $cell) => trim($cell->textContent), iterator_to_array($rows[$criteria]->querySelectorAll('td'), FALSE)));

	}

	private function saveRatings(Participant $eParticipant, Variety $eVariety, \Collection $cCriterion, int $number): void {

		$cCriterionSaved = $cCriterion->slice(0, $number);
		$values = [];

		foreach($cCriterionSaved as $eCriterion) {
			$values[Value::getIndex($eVariety, $eCriterion)] = 4;
		}

		$this->setUser($eParticipant['user']);
		$fw = $this->save($eParticipant, $eVariety, $cCriterionSaved, ['rating' => $values]);
		$this->setUser($this->eUserStaff);

		$this->assertTrue($fw->ok(), $number.' notes saisies, lu : '.json_encode($fw->get()));

	}

	/**
	 * Une note de symptômes : la moyenne et la répartition d'une note, mais la variété la moins touchée
	 * en tête, et hors du rang des notes au tableau, qui se lisent à l'envers.
	 */
	public function testSymptom(): void {

		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Tavelure', ['rating' => 5]);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'Tavelure', ['rating' => 4]);
		$this->saveOne($this->eParticipantMember, $this->eVarietyB, 'Tavelure', ['rating' => 1]);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'overall', ['rating' => 3]);
		$this->saveOne($this->eParticipantMember, $this->eVarietyB, 'overall', ['rating' => 4]);

		[$cVariety, $cCriterion] = SynthesisLib::getByTrial(TrialLib::getById($this->eTrial['id']));

		$symptom = $this->result($cCriterion, 'Tavelure', $this->eVarietyA);
		$this->assertEquals(4.5, $symptom['value'], 'la moyenne des notes de symptômes');
		$this->assertEquals([1 => 0, 2 => 0, 3 => 0, 4 => 1, 5 => 1], $symptom['distribution']);

		$eCriterionSymptom = $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Tavelure')->first();

		$this->assertEquals('value', SynthesisLib::getDefaultSort($eCriterionSymptom), 'la moins touchée d\'abord');
		$sorted = SynthesisLib::sort($eCriterionSymptom, $cVariety, SynthesisLib::getSearch($eCriterionSymptom, NULL));
		$this->assertEquals([$this->eVarietyB['id'], $this->eVarietyA['id']], $sorted, 'la variété la moins touchée en tête');

		$sorted = SynthesisLib::sortTable($cCriterion, SynthesisLib::getSearchTable($cVariety, 'variety-'.$this->eVarietyA['id'].'-'));
		$this->assertEquals($this->getOverall($this->eTrial)['id'], $sorted[0], 'au tableau, la note globale passe devant');
		$this->assertTrue(array_search($eCriterionSymptom['id'], $sorted, TRUE) > 0, 'la note de symptômes ne se range pas avec les notes');

		$lines = new SynthesisUi()->getExport(SynthesisLib::getExport($this->eTrial));
		$symptoms = array_values(array_filter($lines, fn(array $line) => $line[1] === 'Tavelure' and $line[3] !== ''));
		$this->assertEquals(['5', '4', '1'], array_map(fn(array $line) => $line[3], $symptoms), 'l\'export rend le nombre');

	}

	public function testExport(): void {

		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Observations', ['text' => '=1+1']);

		// Écrit sans build() : le test veut exactement ces caractères, que l'export doit rendre tels quels.
		\user\User::model()->update($this->eUserMember, ['firstName' => 'Anne & Co', 'lastName' => "L'Ouvrière"]);

		$lines = new SynthesisUi()->getExport(SynthesisLib::getExport($this->eTrial));

		$cCriterion = CriterionLib::getByTrial($this->eTrial);
		$this->assertEquals(1 + 2 * 2 * $cCriterion->count(), count($lines), 'une ligne par variété, critère et participant, et l\'en-tête');

		$names = array_unique(array_column(array_slice($lines, 1), 2));
		sort($names);
		$expected = ["Anne & Co L'Ouvrière", $this->eParticipantStaff['user']['firstName'].' '.$this->eParticipantStaff['user']['lastName']];
		sort($expected);

		$this->assertEquals($expected, $names, 'les noms en texte brut, sans encodage');

		$flat = json_encode($lines);
		$this->assertFalse(str_contains($flat, (string)$this->eUserMember['email']), 'aucune adresse dans l\'export');

		$line = array_values(array_filter($lines, fn(array $line) => $line[3] === '=1+1'));
		$this->assertEquals(1, count($line), 'la remarque part telle quelle dans les lignes');
		$this->assertEquals("'=1+1", \util\CsvLib::neutralizeFormulas($line[0])[3], 'et se neutralise à l\'écriture du fichier');

	}

	public function testExportAnonymous(): void {

		$eTrial = TrialLib::getById($this->eTrial['id']);

		// L'anonymat ne se pose plus sur un essai lancé (`Trial::properties()`) : le décor l'écrit, comme
		// un essai annoncé anonyme avant son lancement.
		Trial::model()->update($eTrial, ['anonymous' => TRUE]);

		$lines = new SynthesisUi()->getExport(SynthesisLib::getExport($this->eTrial));

		$names = array_unique(array_column(array_slice($lines, 1), 2));
		sort($names);

		$expected = [s("Participant {value}", $this->eParticipantMember['number']), s("Participant {value}", $this->eParticipantStaff['number'])];
		sort($expected);

		$this->assertEquals($expected, $names, 'un essai anonyme n\'exporte que des numéros');

	}

	public function testByParticipant(): void {

		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'overall', ['rating' => 4]);
		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Poids moyen', ['number' => '120', 'note' => 'Petits fruits']);
		$this->saveOne($this->eParticipantMember, $this->eVarietyB, 'Observations', ['text' => 'Belle tenue']);
		$this->saveOne($this->eParticipantStaff, $this->eVarietyA, 'overall', ['rating' => 3]);

		$this->setUser($this->eUserMember);
		$this->assertTrue($this->createPhoto($this->eParticipantMember, $this->eVarietyA, $this->getCriterion($this->eTrial, 'Aspect'), $this->createMedia())->ok(), 'photo posée');
		$this->setUser($this->eUserStaff);

		[$cVariety, $cCriterion, $cParticipant] = SynthesisLib::getByParticipant(TrialLib::getById($this->eTrial['id']));

		$this->assertEquals([$this->eParticipantMember['id'], $this->eParticipantStaff['id']], $cParticipant->getIds(), 'les participants dans l\'ordre de leur numéro');
		$this->assertEquals(2, $cVariety->count());

		$eParticipantMember = $cParticipant[$this->eParticipantMember['id']];

		$numberId = $this->getCriterion($this->eTrial, 'Poids moyen')['id'];
		$aspectId = $this->getCriterion($this->eTrial, 'Aspect')['id'];
		$textId = $this->getCriterion($this->eTrial, 'Observations')['id'];

		// Dans l'ordre de l'essai : les variétés, puis les critères dans chacune.
		$expectedA = array_values(array_filter($cCriterion->getIds(), fn(int $criterionId) => in_array($criterionId, [$numberId, $aspectId], TRUE)));

		$this->assertEquals([$this->eVarietyA['id'], $this->eVarietyB['id']], array_keys($eParticipantMember['observations']), 'les variétés dans l\'ordre de l\'essai');
		$this->assertEquals($expectedA, array_keys($eParticipantMember['observations'][$this->eVarietyA['id']]), 'la remarque et la photo, pas la note seule');
		$this->assertEquals([$textId], array_keys($eParticipantMember['observations'][$this->eVarietyB['id']]), 'la réponse à un critère texte');
		$this->assertEquals(3, $eParticipantMember['observationsCount'], 'une observation par case, photos comprises');

		$number = $eParticipantMember['observations'][$this->eVarietyA['id']][$numberId];
		$this->assertEquals(120.0, (float)$number['answer'], 'la réponse voyage avec sa remarque');
		$this->assertEquals('Petits fruits', $number['eValue']['note']);
		$this->assertEquals(1, $eParticipantMember['observations'][$this->eVarietyA['id']][$aspectId]['cPhoto']->count());

		$eParticipantStaff = $cParticipant[$this->eParticipantStaff['id']];
		$this->assertEquals(0, $eParticipantStaff['observationsCount'], 'une note sans remarque n\'est pas une observation');
		$this->assertEquals([], $eParticipantStaff['observations']);

	}

	public function testByParticipantAnonymous(): void {

		$this->saveOne($this->eParticipantMember, $this->eVarietyA, 'Poids moyen', ['number' => '120', 'note' => 'Petits fruits']);

		// L'anonymat ne se pose plus sur un essai lancé (`Trial::properties()`) : le décor l'écrit, comme
		// un essai annoncé anonyme avant son lancement.
		Trial::model()->update(TrialLib::getById($this->eTrial['id']), ['anonymous' => TRUE]);

		$eTrial = TrialLib::getById($this->eTrial['id']);
		[$cVariety, $cCriterion, $cParticipant] = SynthesisLib::getByParticipant($eTrial);

		$eParticipantMember = $cParticipant[$this->eParticipantMember['id']];
		$number = s("Participant {value}", $eParticipantMember['number']);

		$this->assertEquals($number, $eParticipantMember->getName(), 'hors de l\'équipe, le numéro reste la règle');
		$this->assertEquals($this->eUserMember->getName(), $eParticipantMember->getName(forTeam: TRUE), 'l\'équipe lit le vrai nom');

		// Un contrat que l'œil ne vérifie pas d'un essai à l'autre : la vue de l'équipe nomme les participants anonymes.
		$html = new SynthesisUi()->getByParticipant($eTrial, $cVariety, $cCriterion, $cParticipant);

		$this->assertTrue(str_contains($html, $this->eUserMember->getName()), 'le participant anonyme paraît sous son nom dans la vue de l\'équipe');
		$this->assertFalse(str_contains($html, $number), 'et jamais sous son numéro');

		$this->assertTrue($eParticipantMember['trial']->isOpen(), 'l\'essai est en cours');

		// La carte du membre, qui a observé, puis la carte « Sans remarque ni photo », où se range l'équipe.
		$cardMember = $this->getCard($html, 'trial-participant-'.$this->eParticipantMember['id']);
		$cardNone = $this->getCard($html, 'trial-participant-none');

		$this->assertTrue(str_contains($cardMember, s("Anonyme dans le fichier exporté")), 'l\'anonymat de l\'essai se dit sur la carte du participant, que son drapeau personnel soit posé ou non');
		$this->assertTrue(str_contains($cardNone, s("{value} (anonyme dans le fichier exporté)", $this->eUserStaff->getName())), 'et à côté de son nom dans « Sans remarque ni photo »');

	}

	// Le balisage d'une section de la vue, de son ouverture à sa fermeture.
	private function getCard(string $html, string $id): string {

		$start = strpos($html, '<section id="'.$id.'"');

		if($start === FALSE) {
			return '';
		}

		return substr($html, $start, strpos($html, '</section>', $start) - $start);

	}

	public function testByParticipantRights(): void {

		$url = '/groupe/'.$this->eStructureA['id'].'/essais/'.$this->eTrial['id'].'/par-participant';

		$this->assertEquals('CommunityAction', $this->callPage($this->eUserStaff, $url), 'l\'équipe ouvre la vue par participant');
		$this->assertEquals('NotExistsAction', $this->callPage($this->eUserMember, $url), 'un participant hors de l\'équipe ne l\'ouvre pas');

		// L'équipe d'un autre groupe, par l'adresse de son groupe ou par celle du groupe de l'essai.
		$urlOther = '/groupe/'.$this->eStructureB['id'].'/essais/'.$this->eTrial['id'].'/par-participant';

		$this->assertEquals('NotAllowedAction', $this->callPage($this->eUserOther, $urlOther), 'l\'équipe d\'un autre groupe ne l\'ouvre pas par son adresse');
		$this->assertEquals('NotAllowedAction', $this->callPage($this->eUserOther, $url), 'ni par celle du groupe de l\'essai');

		$eTrialDraft = $this->createTrial();
		$urlDraft = '/groupe/'.$this->eStructureA['id'].'/essais/'.$eTrialDraft['id'].'/par-participant';

		$this->assertEquals('NotExistsAction', $this->callPage($this->eUserStaff, $urlDraft), 'un essai en préparation n\'a pas de vue par participant, même pour l\'équipe');
		$this->assertEquals('NotExistsAction', $this->callPage($this->eUserMember, $urlDraft), 'ni pour un membre');

	}

	/**
	 * La vraie page de l'essai, en GET, au nom de `$eUser`, résolue par `Page::getPages()`. Rend la
	 * classe de l'action levée. Forme reprise de `commercialisation/local/test/Place.t.php`.
	 */
	private function callPage(\user\User $eUser, string $path): string {

		$this->setUser($eUser);

		// `ConnectionLib::checkLogged()` lit la constante, que seule une requête HTTP pose.
		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'GET');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], [], []];

		$data = new \stdClass();
		$data->eUserOnline = $eUser;

		$level = ob_get_level();
		ob_start();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, ltrim($path, '/')), $data);
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} finally {

			while(ob_get_level() > $level) {
				ob_end_clean();
			}

			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			$this->setUser($this->eUserStaff);

		}

	}

}
?>
