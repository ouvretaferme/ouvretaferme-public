<?php
namespace plant;

require_once LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php';

/**
 * Les mots que dit le nom d'une variété (`VarietyTagLib`), du nom jusqu'à la ligne écrite.
 *
 * « Butternut » ou « Batavia rouge » portent leurs mots dès leur création, par l'écran comme par l'API, et les suivent au
 * renommage tant que la structure n'a rien dit de la variété. Un nom à moitié connu ne donne que son type, « F1 » avec lui.
 * Un mot retiré en notant ne revient pas en base, et un mot posé n'est pas un vote. Un avis enregistré garde les mots quand
 * l'écran n'en proposait aucun.
 *
 * L'espèce du cas renvoie à celle du référentiel sans en porter le fqn, comme la seconde d'une même espèce.
 *
 * Les mots sont ceux du vocabulaire commun, l'espèce qui les accepte est posée par le test. La reprise des variétés déjà
 * saisies a aussi son cas dans `data/MigrationIdempotent`, où elle s'arrête en route ; l'entrée par un itinéraire est dans
 * `sequence/SequenceUpdateVarieties`, celle d'un import dans `series/CsvBrinjelVariety`.
 *
 * Lancement : dev/test package=plant file=VarietyTag
 */
class VarietyTagTest extends PlantFixtureTest {

	use \structure\PageReplayFixture;

	private \reference\Plant $ePlantReference;
	private Plant $ePlantTagged;

	/** `[fqn => id]` des mots du vocabulaire lus par le cas. */
	private array $tags;

	public function setUp(): void {

		parent::setUp();

		$this->tags = [];

		$this->ePlantReference = $this->createPlantGlobal();
		$this->accept(['musquee', 'butternut', 'potimarron', 'potiron', 'batavia', 'pommee', 'feuille-de-chene', 'f1', 'demi-long', 'long', 'blanche', 'rouge', 'noir', 'violet', 'ronde', 'coeur-de-boeuf', 'a-rames', 'nain', 'botte', 'epineux', 'lisse', 'plein-champ', 'hiver']);

		$this->ePlantTagged = $this->createPlantOf($this->ePlantReference);

		// La campagne de notation ne sert qu'au légume. Posée dans la mémoïsation et non en base, la production n'atteint pas
		// le cache Redis, qui survivrait à la transaction
		new \ReflectionProperty(\structure\Structure::class, 'cProduction')->setValue(NULL, [$this->eStructure['id'] => new \Collection([new \structure\Production(['fqn' => 'maraichage', 'production' => \reference\ProductionLib::getByFqn('maraichage')])])]);

	}

	public function tearDown(): void {

		new \ReflectionProperty(\structure\Structure::class, 'cProduction')->setValue(NULL, []);

		parent::tearDown();

	}

	public function testNamesMadeOfKnownWords(): void {

		$this->assertNames([
			'Butternut' => ['butternut'],
			'BUTTERNUTS' => ['butternut'],
			'Batavia rouge' => ['batavia', 'rouge'],
			'rouge batavia' => ['batavia', 'rouge'],
			'Batavias rouges' => ['batavia', 'rouge'],
			// L'accord, dans les deux sens : l'espèce accepte « blanche », « ronde », « noir » et « violet »
			'Blanc' => ['blanche'],
			'Blanches' => ['blanche'],
			'Noire et ronde' => ['noir', 'ronde'],
			'Violette' => ['violet'],
			'Épineux' => ['epineux'],
			// Un mot composé se lit entier, et avant le mot qu'il contient
			'Demi-long' => ['demi-long'],
			'Demi longue' => ['demi-long'],
			'Longue' => ['long'],
			'Cœur de bœuf' => ['coeur-de-boeuf'],
			'Coeur de Boeuf rouge' => ['rouge', 'coeur-de-boeuf'],
			'Feuille de chêne' => ['feuille-de-chene'],
			'Fdc rouge' => ['feuille-de-chene', 'rouge'],
			'À rames' => ['a-rames'],
			// Un mot accepté passe avant le mot de conditionnement
			'Botte' => ['botte'],
			'Iceberg' => ['pommee'],
			'Potimaron' => ['potimarron'],
			'Buternut' => ['butternut'],
			// Un type au plus
			'Musquée butternut' => ['butternut'],
			'Potiron potimarron' => ['potimarron'],
		]);

	}

	public function testWordsThatSayNothingDoNotBlock(): void {

		$this->assertNames([
			'Butternut bio' => ['butternut'],
			'Butternut plants greffés 104' => ['butternut'],
			'Mini butternut' => ['butternut'],
			'Butternut moschata' => ['butternut'],
			'Espèces butternut' => ['butternut'],
			'Butternut plein champ' => ['butternut'],
			'Butternut F1' => ['butternut', 'f1'],
		]);

	}

	public function testOtherNamesGiveNothing(): void {

		$this->assertNames(array_fill_keys([
			'Waltham',
			'Cœur rouge',
			'Feuille rouge',
			'Merveille des quatre saisons',
			// Les mots se contredisent
			'Rouge et noir',
			'Butternut potimarron',
			'Nain à rames',
			'Lisse épineux',
			// Rien que la structure ne dise de la variété elle-même
			'F1',
			'Plein champ',
			'Mini',
			'Espèce',
			'',
		], []));

		$this->accept(['potimarron']);
		$this->assertNames(['Potimarron' => ['potimarron'], 'Butternut' => [], 'Potimarron F1' => ['potimarron']]);

		$this->accept([]);
		$this->assertNames(['Potimarron' => []]);

	}

	/** « Granor » n'est pas un mot connu : le type reste vrai, le reste du nom peut dire autre chose. */
	public function testATypeBesideAnUnknownWord(): void {

		$this->assertNames([
			'Butternut Granor' => ['butternut'],
			'Granor (butternut)' => ['butternut'],
			'Butternut Granor F1' => ['butternut', 'f1'],
			'Butternut 2' => ['butternut'],
			'Musquée de Granor' => ['musquee'],
			'Musqué de Granor' => ['musquee'],
			'Feuille de chêne à feuilles Granor' => ['feuille-de-chene'],
			// Ni couleur, ni forme, ni saison
			'Batavia rouge Granor' => ['batavia'],
			'Batavia ronde Granor' => ['batavia'],
			'Batavia Granor hiver' => ['batavia'],
			'Rouge Granor' => [],
			'Rouge Granor F1' => [],
			'Ronde Granor' => [],
			'Granor hiver' => [],
			'Granor F1' => [],
			// Un seul type, celui qui l'emporte compris
			'Musquée butternut Granor' => ['butternut'],
			'Butternut potimarron Granor' => [],
			'Potiron musqué Granor' => [],
			'Batavia rouge et noir Granor' => [],
			// Le nom dit que ce n'est pas ce type
			'Non pommée' => [],
			'Faux-potimarron' => [],
			'Fausse musquée Granor' => [],
			'Fausses musquées' => [],
			'Butternut non traitée' => ['butternut'],
			'Canon potiron' => ['potiron'],
			// Ni que c'est un hybride
			'Butternut Granor non F1' => ['butternut'],
			'Butternut Granor sans F1' => ['butternut'],
			'Butternut Granor non hybride F1' => ['butternut'],
			'Butternut Canon F1' => ['butternut', 'f1'],
			// Une moitié de mot composé ou de lieu
			'Feuille Granor' => [],
			'Batavia feuille Granor' => [],
			'Butternut cœur Granor' => [],
			'Batavia d\'abri Granor' => [],
		]);

		// Un nom entièrement connu garde tous ses mots, ceux de deux types compris
		$this->assertNames(['Potiron musquée' => ['musquee', 'potiron'], 'Batavia rouge F1' => ['batavia', 'f1', 'rouge']]);

		// Un mot que l'espèce n'accepte pas est un mot inconnu
		$this->accept(['potimarron']);
		$this->assertNames(['Potimarron rouge' => ['potimarron'], 'Butternut Granor' => []]);

	}

	public function testEveryTypeStandsBesideAnUnknownWord(): void {

		$types = ['butternut', 'citrouille', 'musquee', 'potimarron', 'potiron', 'spaghetti', 'batavia', 'feuille-de-chene', 'pommee', 'romaine', 'rougette', 'sucrine', 'charentais', 'galia'];

		$this->accept([...$types, 'rouge']);

		foreach($types as $type) {
			$this->assertNames([str_replace('-', ' ', $type).' rouge Granor' => [$type]]);
		}

		// Un type ajouté à ceux qui se contredisent s'ajoute aussi à ceux qui se lisent seuls
		$constants = new \ReflectionClass(VarietyTagLib::class)->getConstants();
		$exclusives = array_filter($constants['EXCLUSIVES'], fn(array $exclusive) => array_intersect(['butternut', 'batavia'], $exclusive) !== []);

		$this->assertEquals(2, count($exclusives), 'témoin : les types de la courge et ceux de la laitue');
		$this->assertEquals([], array_values(array_diff(array_merge(...array_values($exclusives)), $constants['TYPES'])), 'aucun type oublié');

	}

	/** « Verte » et « blonde » disent la même couleur : une batavia est dite blonde, une feuille de chêne verte. */
	public function testGreenAndBlondLettuces(): void {

		$this->accept(['batavia', 'blonde', 'brune', 'feuille-de-chene', 'pommee', 'romaine', 'rouge', 'rougette', 'sucrine', 'verte']);

		$this->assertNames([
			'Batavia blonde' => ['batavia', 'blonde'],
			'Batavia verte' => ['batavia', 'blonde'],
			'Vertes batavias' => ['batavia', 'blonde'],
			'Batavia blonde verte' => ['batavia', 'blonde'],
			'Batavia rouge' => ['batavia', 'rouge'],
			'Batavia brune' => ['batavia', 'brune'],
			'Feuille de chêne verte' => ['feuille-de-chene', 'verte'],
			'Feuille de chêne blonde' => ['feuille-de-chene', 'verte'],
			'Fdc blonde' => ['feuille-de-chene', 'verte'],
			'Feuille de chêne verte blonde' => ['feuille-de-chene', 'verte'],
			'Feuille de chêne rouge' => ['feuille-de-chene', 'rouge'],
			'Feuille de chêne brune' => ['brune', 'feuille-de-chene'],
			// Les autres types, et une couleur seule, gardent le mot écrit
			'Romaine verte' => ['romaine', 'verte'],
			'Romaine blonde' => ['blonde', 'romaine'],
			'Pommée verte' => ['pommee', 'verte'],
			'Pommée blonde' => ['blonde', 'pommee'],
			'Rougette verte' => ['rougette', 'verte'],
			'Rougette blonde' => ['blonde', 'rougette'],
			'Sucrine verte' => ['sucrine', 'verte'],
			'Sucrine blonde' => ['blonde', 'sucrine'],
			'Verte' => ['verte'],
			'Blonde' => ['blonde'],
			'Romaine blonde verte' => [],
			'Blonde verte' => [],
			'Batavia verte et rouge' => [],
			'Batavia verte Granor' => ['batavia'],
			'Batavia blonde verte Granor' => ['batavia'],
		]);

	}

	/** Un lieu ne fait pas renoncer, que l'espèce accepte ces mots ou non, et ne se lit jamais comme un mot de la variété. */
	public function testPlacesNeverBlockNorCount(): void {

		$names = [
			'Batavia plein champ' => ['batavia'],
			'Batavia rouge sous abri' => ['batavia', 'rouge'],
			'Batavia plein champs' => ['batavia'],
			'Batavia sous abris' => ['batavia'],
			'Plein champ' => [],
			'Sous abri' => [],
			// Une moitié de lieu est un mot inconnu
			'Batavia plein' => [],
			'Batavia abri' => [],
		];

		$this->accept(['batavia', 'rouge']);
		$this->assertNames($names);

		$this->accept(['batavia', 'rouge', 'plein-champ', 'sous-abri']);
		$this->assertNames($names);

	}

	public function testMelonTypes(): void {

		$this->accept(['f1', 'charentais', 'galia', 'jaune', 'vert']);

		$this->assertNames([
			'Charentais' => ['charentais'],
			'Charentais F1' => ['f1', 'charentais'],
			'Galia' => ['galia'],
			'Jaune' => ['jaune'],
			'Vert' => ['vert'],
			// Son écorce jaunit à maturité : le type l'emporte
			'Charentais jaune' => ['charentais'],
			'Galia jaune' => ['galia'],
			'Charentais vert' => [],
			'Galia vert' => [],
			'Charentais galia' => [],
			'Canari' => [],
		]);

	}

	public function testSpaghettiSquash(): void {

		$this->accept(['butternut', 'potimarron', 'potiron', 'citrouille', 'jaune', 'spaghetti']);

		$this->assertNames([
			'Spaghetti' => ['spaghetti'],
			'Spaghettis' => ['spaghetti'],
			'Spaguetti' => ['spaghetti'],
			'Spagetti' => ['spaghetti'],
			'Spagheti' => ['spaghetti'],
			'Spaghetti jaune' => ['jaune', 'spaghetti'],
			'Butternut spaghetti' => [],
			'Spaghetti potimarron' => [],
			'Potiron spaghetti' => [],
			'Citrouille spaghetti' => [],
			// « Végétal » ne se tait qu'à côté de spaghetti
			'Spaghetti Végétal' => ['spaghetti'],
			'SPAGHETTI VEGETAL' => ['spaghetti'],
			'Spaguetti végétale' => ['spaghetti'],
			'Spaghettis végétaux' => ['spaghetti'],
			'Végétal' => [],
			'Spaghetti jaune végétal' => ['jaune', 'spaghetti'],
			'Butternut jaune végétal' => ['butternut'],
			'Spaghetti jaune végétal Tivoli' => ['spaghetti'],
		]);

	}

	public function testCreatedWithTheWordsOfItsName(): void {

		$votes = VarietyLib::countVotes();

		$this->assertTags(['batavia', 'rouge'], $this->createNamed('Batavia rouge'), 'créée par le Lib');
		$this->assertTags(['batavia', 'f1'], $this->createNamed('Batavia rouge de la voisine F1'), 'un nom à moitié connu ne donne que son type');
		$this->assertTags([], $this->createNamed('Rouge de la voisine'), 'un nom à moitié connu et sans type');
		$this->assertTags([], $this->createNamed('Batavia rouge', $this->createPlant()), 'une espèce hors du référentiel');

		$create = $this->callApi('POST', 'plantVariety', body: [
			'plant' => $this->ePlantTagged['id'],
			'name' => 'Butternut',
			'supplierSeed' => NULL,
			'supplierPlant' => NULL,
			'weightSeed1000' => NULL,
			'numberPlantKilogram' => NULL
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));
		$this->assertTags(['butternut'], new Variety(['id' => $create['body']['id']]), 'créée par l\'API');

		$eVarietySaved = $this->read(new Variety(['id' => $create['body']['id']]));

		$this->assertEquals([Variety::WAITING, NULL], [$eVarietySaved['ratingStatus'], $eVarietySaved['ratingOverall']], 'elle attend encore l\'avis de la structure');
		$this->assertEquals($votes, VarietyLib::countVotes(), 'un mot n\'est pas un vote');

	}

	/** `setReference()` sort aussitôt quand la variété du référentiel est déjà choisie. */
	public function testCreatedUnderAChosenReference(): void {

		$eVarietyReference = $this->createVarietyGlobal($this->ePlantReference);

		$eVariety = $this->createNamed('Butternut', values: ['fqn' => $eVarietyReference['fqn'], 'reference' => $eVarietyReference]);

		$this->assertTags(['butternut'], $eVariety, 'la variété du référentiel est choisie');
		$this->assertTrue($this->read($eVariety)['reference']->is($eVarietyReference), 'et elle le reste');

	}

	public function testRenamedFollowsItsNewName(): void {

		$eVariety = $this->createNamed('Butternut');

		$this->rename($eVariety, 'Potimarron');
		$this->assertTags(['potimarron'], $eVariety, 'un autre nom connu');

		$this->rename($eVariety, 'Waltham');
		$this->assertTags([], $eVariety, 'un nom inconnu');

		$this->rename($eVariety, 'Butternut Granor F1');
		$this->assertTags(['butternut', 'f1'], $eVariety, 'un type et un nom inconnu');

		$this->rename($eVariety, 'Batavia');
		$this->assertTags(['batavia'], $eVariety, 'de nouveau un nom connu');

		VarietyLib::updateRatingStatus($eVariety, Variety::SKIPPED);
		$this->rename($eVariety, 'Batavia rouge');
		$this->assertTags(['batavia', 'rouge'], $eVariety, 'ignorée par la structure, qui n\'en a rien dit');

	}

	public function testRenamedKeepsWhatTheStructureSaid(): void {

		foreach([
			'un mot choisi' => ['tags' => ['butternut', 'rouge']],
			'un mot retiré' => ['tags' => []],
			'une note' => ['tags' => ['butternut'], 'ratingOverall' => 4],
			'un commentaire' => ['tags' => ['butternut'], 'ratingComment' => 'Se garde bien'],
			'un avis sur les seuls critères' => ['tags' => ['butternut'], 'ratingStatus' => Variety::RATED],
		] as $case => $values) {

			$eVariety = $this->createNamed('Butternut', $this->createPlantOf($this->ePlantReference));

			$this->set($eVariety, $values);
			$this->rename($eVariety, 'Potimarron');

			$this->assertTags($values['tags'], $eVariety, $case);

		}

		$eVarietyOwn = $this->createNamed('Butternut', $this->createPlant());

		$this->rename($eVarietyOwn, 'Potimarron');

		$this->assertTags([], $eVarietyOwn, 'une espèce hors du référentiel');

	}

	/** L'avis arrive d'un autre écran, après la lecture de la variété et avant son renommage. */
	public function testRenamedReadsTheRatingUnderLock(): void {

		$eVariety = $this->read($this->createNamed('Butternut'));

		$this->set($eVariety, ['ratingStatus' => Variety::RATED]);

		$this->assertEquals(Variety::WAITING, $eVariety['ratingStatus'], 'témoin : l\'élément garde ce qu\'il a lu');

		$this->rename($eVariety, 'Potimarron');

		$this->assertTags(['butternut'], $eVariety, 'l\'avis donné entre-temps compte');

		$eVariety['name'] = 'Batavia';
		$queries = \Database::capture(fn() => VarietyLib::update($eVariety, ['name']));

		$lock = $this->findLock($queries, $eVariety);
		$write = $this->findQuery($queries, fn(string $query) => str_starts_with($query, 'UPDATE') and str_contains($query, '`plantVariety`'));

		$this->assertTrue($write !== NULL, 'témoin : le nom s\'écrit');
		$this->assertTrue($lock !== NULL and $lock < $write, 'la variété se verrouille avant de s\'écrire');

	}

	/** Retirer un mot passe par l'écran de notation, supprimer l'avis aussi : la page propose, elle n'écrit pas. */
	public function testARemovedWordStaysRemoved(): void {

		$eVariety = $this->createNamed('Butternut');

		$this->play('doRate', ['id' => $eVariety['id'], 'tags' => [], 'ratingOverall' => '', 'ratingComment' => '', 'weightSeed1000' => '']);
		$this->assertTags([], $eVariety, 'le mot est retiré');

		$this->assertEquals([], $this->open($eVariety), 'rouvert, l\'écran ne le propose pas : la structure s\'est prononcée');

		$this->play('doDeleteRating', ['id' => $eVariety['id'], 'ratingOverall' => '', 'ratingComment' => '']);
		$this->assertEquals(Variety::WAITING, $this->read($eVariety)['ratingStatus'], 'témoin : plus d\'avis');

		$this->assertEquals([$this->tags['butternut']], $this->open($eVariety), 'l\'avis supprimé, l\'écran le propose');
		$this->assertTags([], $eVariety, 'sans l\'écrire');

		$this->rename($eVariety, 'Potimarron');

		$this->assertTags([], $eVariety, 'et un renommage ne le remplace pas');

	}

	/** Un formulaire ne poste rien d'une liste entièrement décochée, ni d'une liste qu'il n'a pas montrée. */
	public function testARatingWithoutWordsEmptiesOnlyWhatTheScreenShowed(): void {

		$rate = ['ratingOverall' => '4', 'ratingComment' => '', 'weightSeed1000' => ''];

		$eVarietyChosen = $this->createNamed('Batavia rouge');

		$this->play('doRate', ['id' => $eVarietyChosen['id'], 'tags' => [$this->tags['batavia']]] + $rate);
		$this->assertTags(['batavia'], $eVarietyChosen, 'un mot sur deux gardé');

		$this->play('doRate', ['id' => $eVarietyChosen['id']] + $rate);
		$this->assertTags([], $eVarietyChosen, 'l\'écran en proposait : tout est décoché');

		$eVariety = $this->createNamed('Butternut');

		$this->accept([]);
		$this->assertEquals(0, \reference\PlantTagLib::getByPlant($this->ePlantTagged)->count(), 'témoin : l\'espèce ne propose plus rien');

		$this->play('doRate', ['id' => $eVariety['id']] + $rate);
		$this->assertTags(['butternut'], $eVariety, 'l\'écran n\'en proposait pas : le mot reste');
		$this->assertEquals([Variety::RATED, 4], array_values($this->read($eVariety)->extracts(['ratingStatus', 'ratingOverall'])), 'et l\'avis est enregistré');

	}

	public function testOnlyASpeciesOfTheReferentialProposesWords(): void {

		$this->assertEquals(NULL, Plant::model()->select(['fqn'])->whereId($this->ePlantTagged)->get()['fqn'], 'témoin : l\'espèce n\'a que la référence');

		$ids = \reference\PlantTagLib::getByPlant($this->ePlantTagged)->getIds();
		$expected = array_values($this->tags);

		sort($ids);
		sort($expected);

		$this->assertEquals($expected, $ids, 'les mots de l\'espèce du référentiel');
		$this->assertEquals(0, \reference\PlantTagLib::getByPlant($this->createPlant())->count(), 'aucun hors du référentiel');

	}

	public function testTheRatingScreenProposesTheWords(): void {

		$cases = [
			'Butternut F1' => ['butternut', 'f1'],
			'Butternut Tiana F1' => ['butternut', 'f1'],
			'Butternut Tiana' => ['butternut'],
			'Tiana F1' => ['f1'],
			'Tiana' => [],
		];

		foreach($cases as $name => $fqns) {

			$eVariety = $this->createNamed($name);
			$this->set($eVariety, ['tags' => []]);

			$this->assertEquals(array_map(fn(string $fqn) => $this->tags[$fqn], $fqns), $this->open($eVariety), 'l\'écran de « '.$name.' »');

		}

	}

	public function testFillTheVarietiesAlreadyThere(): void {

		$cases = [
			'Butternut' => [[], ['butternut']],
			'Batavia rouge' => [[], ['batavia', 'rouge']],
			'Rouge batavia' => [['ratingStatus' => Variety::SKIPPED], ['batavia', 'rouge']],
			'Butternut Waltham' => [[], ['butternut']],
			'Rouge Waltham' => [[], []],
			'Potimarron' => [['tags' => ['rouge']], ['rouge']],
			'Potimarrons' => [['ratingStatus' => Variety::RATED], []],
			'Batavia' => [['ratingOverall' => 3], []],
			'Batavias' => [['ratingComment' => 'Monte vite'], []],
		];

		$varieties = [];

		foreach($cases as $name => [$values]) {
			$varieties[$name] = $this->createNamed($name);
			$this->set($varieties[$name], $values + ['tags' => []]);
		}

		$eVarietyOwn = $this->createNamed('Butternut', $this->createPlant());

		// Même base, autre structure : la reprise de l'une ne touche pas l'autre
		$eVarietyOther = $this->createNamed('Butternut verte');
		$this->set($eVarietyOther, ['tags' => [], 'name' => 'Butternut rouge']);
		Variety::model()->whereId($eVarietyOther)->update(['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		$votes = VarietyLib::countVotes();

		foreach(['au premier passage', 'rejouée'] as $label) {

			$written = VarietyTagLib::fillByStructure($this->eStructure);

			foreach($cases as $name => [, $expected]) {
				$this->assertTags($expected, $varieties[$name], $label.', « '.$name.' »');
			}

			$this->assertTags([], $eVarietyOwn, $label.', une espèce hors du référentiel');
			$this->assertTags([], $eVarietyOther, $label.', une autre structure');

			if($label === 'rejouée') {
				$this->assertEquals(0, $written, 'rejouée, elle n\'écrit rien');
			} else {
				$this->assertTrue($written >= 3, 'elle compte ce qu\'elle écrit');
			}

		}

		$this->assertEquals($votes, VarietyLib::countVotes(), 'les votes communs ne bougent pas');

		$this->requireVarietyUnknown();
		$this->assertEquals([[], []], Variety::model()->select(['id', 'tags'])->whereId('IN', [PlantSetting::VARIETY_MIX, PlantSetting::VARIETY_UNKNOWN])->getCollection()->getColumn('tags'), 'les deux variétés réservées restent sans mot');

	}

	/**
	 * La copie d'une structure école vide les mots, puis `SchoolLib::placeTags()` repose ceux du nom, une autre base étant
	 * connectée. Le script qui l'appelle efface et recopie une structure entière : il ne se joue pas ici.
	 */
	public function testSchoolCopyGetsTheWordsBack(): void {

		$eVariety = $this->createNamed('Butternut');
		$this->set($eVariety, ['tags' => []]);

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		[$written, $connected] = \structure\StructureLib::keepConnection(function() use($eStructureOther) {

			\structure\StructureLib::connectDatabase($eStructureOther, migrate: FALSE);

			return [\structure\SchoolLib::placeTags($this->eStructure['id']), \structure\Structure::getConnected()['id']];

		});

		$this->assertTrue($written >= 1, 'elle compte ce qu\'elle écrit');
		$this->assertEquals(\structure\FixtureLib::F2, $connected, 'la structure connectée avant l\'est encore');
		$this->assertTags(['butternut'], $eVariety, 'le mot du nom est revenu');

	}

	/** Rend l'espèce du référentiel preneuse de ces mots, dans cet ordre. */
	private function accept(array $fqns): void {

		foreach($fqns as $fqn) {

			$ePlantTag = \reference\PlantTag::model()
				->select(['id'])
				->whereFqn($fqn)
				->get();

			if($ePlantTag->empty()) {

				$ePlantTag = new \reference\PlantTag(['fqn' => $fqn, 'usage' => \reference\PlantTag::VEGETABLE, 'name' => $fqn]);

				\reference\PlantTagLib::create($ePlantTag);

			}

			$this->tags[$fqn] = $ePlantTag['id'];

		}

		$this->ePlantReference['tagsAccepted'] = array_map(fn(string $fqn) => $this->tags[$fqn], $fqns);

		// Hors de build() : les mots d'une espèce du référentiel ne se saisissent par aucun formulaire
		\reference\Plant::model()
			->select('tagsAccepted')
			->update($this->ePlantReference);

	}

	private function createPlantOf(\reference\Plant $ePlantReference): Plant {

		$ePlant = $this->createPlant();
		$ePlant['reference'] = $ePlantReference;
		$ePlant['usageVegetable'] = TRUE;
		$ePlant['productions'] = [\reference\ProductionLib::getByFqn('maraichage')['id'], \reference\ProductionLib::getByFqn('legume')['id']];

		// Hors de build() : seule la copie du référentiel pose ces valeurs
		Plant::model()
			->select(['reference', 'usageVegetable', 'productions'])
			->update($ePlant);

		return $ePlant;

	}

	private function createNamed(string $name, Plant $ePlant = new Plant(), array $values = []): Variety {

		$eVariety = new Variety($values + [
			'name' => $name,
			'structure' => $this->eStructure,
			'plant' => $ePlant->notEmpty() ? $ePlant : $this->ePlantTagged,
			'supplierSeed' => new \work\Supplier(),
			'supplierPlant' => new \work\Supplier(),
		]);

		$fw = new \FailWatch();

		VarietyLib::create($eVariety);

		$this->assertTrue($fw->ok(), 'la variété « '.$name.' » se crée');

		return $eVariety;

	}

	private function rename(Variety $eVariety, string $name): void {

		$eVariety['name'] = $name;

		$fw = new \FailWatch();

		VarietyLib::update($eVariety, ['name']);

		$this->assertTrue($fw->ok(), 'le nom « '.$name.' » est accepté');

	}

	/** Hors de build(), et sans toucher à l'élément : ce qu'un autre écran, ou un état d'avant le lot, a laissé en base. */
	private function set(Variety $eVariety, array $values): void {

		if(isset($values['tags'])) {
			$values['tags'] = array_map(fn(string $fqn) => $this->tags[$fqn], $values['tags']);
		}

		Variety::model()
			->whereStructure($this->eStructure)
			->whereId($eVariety)
			->update($values);

	}

	private function read(Variety $eVariety): Variety {

		return Variety::model()
			->select(['id', 'structure', 'name', 'plant', 'reference', 'tags', 'ratingStatus', 'ratingOverall', 'ratingComment'])
			->whereId($eVariety)
			->get();

	}

	private function play(string $action, array $input, string $method = 'POST'): void {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get();

		$this->assertDecorPresent($eUser->notEmpty(), 'le décor porte le compte decor.f1.admin@example.org');

		$thrown = $this->replayPage('plant/varietyRating', $action, $method, $eUser, $input + ['structure' => $this->eStructure['id']], rethrow: TRUE);

		$this->assertTrue($thrown instanceof \ViewAction, $action.' : '.$this->describeThrown($thrown));

	}

	/** Les mots que l'écran de notation montre cochés. */
	private function open(Variety $eVariety): array {

		$this->play('drawer', ['id' => $eVariety['id']], 'GET');

		return $this->getElementReplayed()['tags'];

	}

	private function assertTags(array $fqns, Variety $eVariety, string $case): void {

		$this->assertEquals(array_map(fn(string $fqn) => $this->tags[$fqn], $fqns), $this->read($eVariety)['tags'], $case);

	}

	private function assertNames(array $names): void {

		$fqns = array_flip($this->tags);

		foreach($names as $name => $expected) {
			$this->assertEquals($expected, array_map(fn(int $tag) => $fqns[$tag], VarietyTagLib::getByPlant($this->ePlantTagged, [$name])[0]), '« '.$name.' »');
		}

	}

}
?>
