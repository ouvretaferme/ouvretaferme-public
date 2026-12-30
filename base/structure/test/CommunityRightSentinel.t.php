<?php
namespace structure;

/**
 * La déclaration des droits de partage dit-elle encore la vérité du code ?
 *
 * `CommunityRightLib` est le seul endroit du dépôt qui apparie un droit et ce que
 * chaque type de groupe en fait. Rien ne rappellera cette table à qui ajoutera un type de groupe
 * de plus, ou renommera une colonne de partage, dans six mois depuis un autre package : d'où cette
 * sentinelle, qui ne vérifie aucun comportement mais un **inventaire**, et échoue en nommant
 * l'écart.
 *
 * Elle compare dans les deux sens : le couple apparu qu'on n'a pas déclaré, et la déclaration
 * devenue fausse parce que la colonne ou le type a disparu.
 *
 * ⚠️ Les deux tables portent les mêmes noms de droit, et ce n'est pas une commodité : `Community`
 * dit ce que le groupe demande, `Affiliation` ce que la ferme accorde, et les comparer suppose de
 * les nommer pareil. La sentinelle exige donc la colonne des deux côtés.
 *
 * Lancement : dev/test package=structure file=CommunityRightSentinel
 */
class CommunityRightSentinelTest extends \Test {

	private function getTypes(): array {

		$types = Structure::model()->getPropertyEnum('communityType');

		sort($types);

		return $types;

	}

	/**
	 * Chaque droit déclaré porte-t-il ses deux colonnes réelles, et chaque type ?
	 *
	 * Une clé sans colonne écrirait dans le vide, et un type manquant ferait lever `getRegime()`
	 * sur un `Undefined array key` — c'est-à-dire sur l'écran d'un groupe, en production, plutôt
	 * qu'ici.
	 */
	public function testEveryRightIsAColumnOnBothTablesAndCoversEveryType(): void {

		$community = Community::model()->getProperties();
		$affiliation = Affiliation::model()->getProperties();
		$types = $this->getTypes();

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			$this->assertTrue(in_array($right, $community, TRUE), "la colonne ".$right." existe encore sur Community");
			$this->assertTrue(in_array($right, $affiliation, TRUE), "la colonne ".$right." existe encore sur Affiliation");

			$declared = array_keys($definition['types']);
			sort($declared);

			$this->assertEquals($types, $declared, "le droit ".$right." déclare chaque type");

		}

	}

	/**
	 * Aucun régime hors des trois.
	 *
	 * Une faute de frappe ne lèverait rien : `accepts()` compare à ce qui ouvre, donc un régime
	 * inconnu ferme le droit sur un écran où on l'attendait, sans message. Ici il est nommé.
	 */
	public function testEveryRegimeIsDeclared(): void {

		$regimes = [CommunityRightLib::ABSENT, CommunityRightLib::IMPOSED, CommunityRightLib::OPTIONAL];

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			foreach($definition['types'] as $type => $regime) {
				$this->assertTrue(in_array($regime, $regimes, TRUE), "le régime de ".$right." sur ".$type." est déclaré");
			}

		}

	}

	/**
	 * Aucune clé de déclaration hors de celles que le Lib lit.
	 *
	 * ⚠️ Une clé mal orthographiée ne lève rien, elle est ignorée : `audienceTo` au lieu de
	 * `audiencesTo` rouvrirait aux producteurs ce que le type leur ferme.
	 */
	public function testEveryKeyIsRead(): void {

		$keys = ['types', 'audiencesTo', 'reach', 'imposedTo', 'startWith', 'uncheckedAtJoin'];

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			$unknown = array_diff(array_keys($definition), $keys);

			$this->assertEquals([], array_values($unknown), "le droit ".$right." déclare des clés que personne ne lit : ".implode(', ', $unknown));

		}

	}

	/**
	 * `imposedTo` ne se déclare que sur un type qui impose le droit, et parmi ses publics.
	 *
	 * Sur un type au choix ou absent, la clé ne serait jamais lue et laisserait croire à une
	 * restriction qui n'existe pas. Hors des publics du droit, elle accorderait un public que les
	 * écrans de réglage ne montrent nulle part.
	 */
	public function testImposedAudiencesBoundToImposedTypes(): void {

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			foreach($definition['imposedTo'] ?? [] as $type => $audiences) {

				$this->assertEquals(CommunityRightLib::IMPOSED, $definition['types'][$type], "le droit ".$right." borne les publics imposés du type ".$type.", qui ne l'impose pas");
				$this->assertDiffer([], $audiences, "le droit ".$right." n'impose rien au type ".$type);

				$outside = array_diff($audiences, CommunityRightLib::AUDIENCES);

				$this->assertEquals([], array_values($outside), "le droit ".$right." impose au type ".$type." des publics qu'il n'a pas : ".implode(', ', $outside));

			}

		}

	}

	/**
	 * `startWith` ne se déclare que sur un type où le droit est au choix, et ne nomme que des
	 * fonctionnalités que ce type peut allumer.
	 *
	 * Sur un type qui impose le droit ou ne l'a pas, la mise en route n'a pas de question à poser et
	 * la clé ne serait jamais lue. Une fonctionnalité inconnue ou absente du type ne s'allumerait
	 * jamais, et l'étape de partage disparaîtrait pour toujours sans que rien ne le dise.
	 */
	public function testStartWithBoundToOptionalTypesAndTheirFeatures(): void {

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			foreach($definition['startWith'] ?? [] as $type => $features) {

				$this->assertEquals(CommunityRightLib::OPTIONAL, $definition['types'][$type], "le droit ".$right." attend une fonctionnalité au démarrage du type ".$type.", où il n'est pas au choix");
				$this->assertDiffer([], $features, "le droit ".$right." n'attend aucune fonctionnalité au démarrage du type ".$type);

				foreach($features as $feature) {

					$isFeature = array_key_exists($feature, CommunityFeatureLib::FEATURES);

					$this->assertTrue($isFeature, "le droit ".$right." attend au démarrage ".$feature.", qui n'est pas une fonctionnalité");

					// getCommunityTypes() lève sur une fonctionnalité inconnue, et l'exception arrêterait la méthode avant les écarts suivants
					if($isFeature === FALSE) {
						continue;
					}

					$this->assertTrue(in_array($type, CommunityFeatureLib::getCommunityTypes($feature), TRUE), "le droit ".$right." attend au démarrage du type ".$type." la fonctionnalité ".$feature.", que ce type ne peut pas allumer");

				}

			}

		}

	}

	/**
	 * `uncheckedAtJoin` ne se déclare que sur un type où le droit est au choix.
	 *
	 * Imposé, le droit n'est pas sur le formulaire d'entrée et la ferme ne le refuse pas : la clé y ferait croire l'inverse.
	 */
	public function testUncheckedAtJoinBoundToOptionalTypes(): void {

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			foreach($definition['uncheckedAtJoin'] ?? [] as $type) {
				$this->assertEquals(CommunityRightLib::OPTIONAL, $definition['types'][$type], "le droit ".$right." s'éteint à l'entrée du type ".$type.", où il n'est pas au choix");
			}

		}

	}

	/**
	 * `audiencesTo` ne se déclare que sur un type où le droit est au choix, et parmi ses publics.
	 *
	 * Sur un type qui impose le droit ou ne l'a pas, la clé n'est lue qu'en repli de `imposedTo`, et
	 * laisserait croire à une restriction que `imposedTo` dit déjà. Hors des publics du droit, elle
	 * proposerait un public que la colonne ne sait pas porter ; vide, le droit n'aurait plus personne
	 * à qui s'ouvrir sans quitter les écrans de réglage.
	 */
	public function testTypeAudiencesBoundToOptionalTypes(): void {

		foreach(CommunityRightLib::RIGHTS as $right => $definition) {

			foreach($definition['audiencesTo'] ?? [] as $type => $audiences) {

				$this->assertEquals(CommunityRightLib::OPTIONAL, $definition['types'][$type], "le droit ".$right." borne les publics du type ".$type.", où il n'est pas au choix");
				$this->assertDiffer([], $audiences, "le droit ".$right." ne s'ouvre à aucun public sur le type ".$type);

				$outside = array_diff($audiences, CommunityRightLib::AUDIENCES);

				$this->assertEquals([], array_values($outside), "le droit ".$right." ouvre au type ".$type." des publics qu'il n'a pas : ".implode(', ', $outside));

			}

		}

	}

	/**
	 * Les publics sont ceux du `set` des deux colonnes, et pas une liste écrite à côté.
	 *
	 * ⚠️ C'est le contrôle qui a le plus de chances de servir : ajouter un public est une ligne de
	 * `.yml`, et rien n'obligerait à l'ajouter ici. Les écrans ne montreraient alors que deux
	 * colonnes sur trois, sans erreur.
	 */
	public function testAudiencesMatchTheColumnSet(): void {

		$declared = CommunityRightLib::AUDIENCES;
		sort($declared);

		foreach(['Community' => Community::model(), 'Affiliation' => Affiliation::model()] as $name => $mModule) {

			foreach(array_keys(CommunityRightLib::RIGHTS) as $right) {

				$set = $mModule->getPropertySet($right);
				sort($set);

				$this->assertEquals($declared, $set, "les publics de ".$right." sur ".$name." sont ceux de AUDIENCES");

			}

		}

	}

	/**
	 * L'exception qui a motivé le lot : la formation impose la production, et la copie aux seuls formateurs.
	 *
	 * Elle vivait en dur dans `Structure::hasCommunityShare()`. La déclarer ici ne suffit pas à
	 * garantir qu'elle n'est pas aussi restée là-bas ; ce que ce cas garde, c'est qu'on ne la
	 * reprenne pas silencieusement en la passant à `OPTIONAL` un jour de ménage. La copie y était
	 * absente jusqu'au 27/09/2026 : les étudiants n'en reçoivent toujours rien.
	 */
	public function testEducationImposesProductionAndCopyToStaff(): void {

		$eStructureEducation = new Structure(['type' => Structure::COMMUNITY, 'communityType' => Structure::EDUCATION]);

		$this->assertEquals(CommunityRightLib::IMPOSED, CommunityRightLib::getRegime($eStructureEducation, 'shareProduction'));
		$this->assertEquals(CommunityRightLib::IMPOSED, CommunityRightLib::getRegime($eStructureEducation, 'shareProductionExport'));
		$this->assertEquals([Community::STAFF], CommunityRightLib::getGranted($eStructureEducation, 'shareProductionExport', new \Set()));
		$this->assertEquals(['shareProduction', 'shareProductionExport'], CommunityRightLib::getRights($eStructureEducation));

	}

	/**
	 * Une structure comptable n'a aucun droit, donc son onglet de partage n'a rien à montrer.
	 */
	public function testAccountingHasNoRightAtAll(): void {

		$eStructureAccounting = new Structure(['type' => Structure::COMMUNITY, 'communityType' => Structure::ACCOUNTING]);

		$this->assertEquals([], CommunityRightLib::getRights($eStructureAccounting));

	}

	/**
	 * Un droit forgé et un groupe sans type se refusent, ils ne lèvent pas.
	 */
	public function testForgedRightAndTypelessGroupAreRefused(): void {

		$eStructureNetwork = new Structure(['type' => Structure::COMMUNITY, 'communityType' => Structure::NETWORK]);
		$eStructureTypeless = new Structure(['type' => Structure::COMMUNITY, 'communityType' => NULL]);
		$eStructureProducer = new Structure(['type' => Structure::PRODUCER, 'communityType' => NULL]);

		$this->assertFalse(CommunityRightLib::accepts($eStructureNetwork, 'shareEverything'));

		$this->assertFalse(CommunityRightLib::accepts($eStructureTypeless, 'shareProduction'));
		$this->assertFalse(CommunityRightLib::accepts($eStructureProducer, 'shareProduction'));

	}

}
?>
