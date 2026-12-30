<?php
namespace catalog;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Dupliquer un catalogue sous un nom déjà pris se refuse avant toute offre, et le formulaire se ferme à qui ne peut
 * pas l'envoyer.
 *
 * L'unicité du nom n'est jugée qu'à l'insertion (`CatalogLib::create()`), qui la rend en refus sans lever : la
 * duplication continuait sur un catalogue sans id, écrivait ses offres hors de tout catalogue, puis levait au
 * recompte. Un catalogue source sans offre finissait sur « Catalogue dupliqué » sans rien créer.
 *
 * Isolation : \dev\ApiTest ouvre une transaction par méthode et l'annule en tearDown(). Le catalogue du décor survit au
 * `rollBack()` du refus (`openTestTransaction()`, `framework/core/Module.php`), et reste le seul à porter son nom.
 *
 * Lancement : dev/test package=catalog file=CatalogDuplicateName
 */
class CatalogDuplicateNameTest extends CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CatalogModel();
	}

	public function testTakenNameIsRefused(): void {

		$name = 'zzCatalogue '.uniqid();

		$eCatalog = new Catalog([
			'structure' => $this->eStructure,
			'name' => $name,
			'type' => Catalog::PRIVATE,
		]);

		$fw = new \FailWatch();

		$eCatalog->build(['name', 'type'], ['name' => $name, 'type' => Catalog::PRIVATE], new \PropertyList('create'));

		$fw->validate();

		CatalogLib::create($eCatalog);

		$eCatalog = CatalogLib::getById($eCatalog['id']);

		$eCatalogNew = CatalogLib::buildDuplicate($eCatalog, ['name' => $name]);

		$this->assertTrue($fw->ok(), 'le nom est déjà refusé à la saisie, le cas ne joue plus la duplication');

		$thrown = NULL;

		try {
			CatalogLib::duplicate($eCatalogNew);
		} catch(\FailAction $e) {
			$thrown = $e;
		}

		$this->assertTrue($thrown !== NULL, 'une duplication sous un nom pris se dit réussie');
		$this->assertTrue($fw->has('Catalog::name.duplicate'), 'le refus ne nomme pas le nom pris : '.json_encode($fw->get()));
		$this->assertTrue($eCatalogNew->exists() === FALSE, 'la copie a reçu un id');
		$this->assertEquals([$eCatalog['id']], Catalog::model()->whereStructure($this->eStructure)->whereName($name)->getColumn('id'), 'le catalogue du décor n\'est plus seul à porter ce nom');

	}

	/** Une personne qui vend sans gérer la structure voit les catalogues, et n'en duplique aucun. */
	public function testFormClosedLikeItsSubmission(): void {

		$eCatalog = new Catalog([
			'structure' => $this->eStructure,
			'name' => 'zzCatalogue '.uniqid(),
			'type' => Catalog::PRIVATE,
		]);

		CatalogLib::create($eCatalog);

		$eUser = \user\UserLib::getByEmail('decor.f1.planning@example.org');

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

		// Le rôle s'ouvre sur une copie, en mémoire : écrit en base, il entrerait dans le cache des rôles que partage la dev
		$eMember = $this->eStructure->getMember();
		$eMember['role'] = clone $eMember['role'];
		$eMember['role']['selling'] = TRUE;

		$this->assertTrue($this->eStructure->canWriteSelling() and $this->eStructure->canManage() === FALSE, 'le membre du décor vend sans gérer la structure');

		foreach(['duplicate' => 'GET', 'doDuplicate' => 'POST'] as $name => $method) {

			$thrown = $this->replayPage('catalog/catalog', $name, $method, $eUser, ['id' => (string)$eCatalog['id'], 'name' => 'Copie']);

			$this->assertTrue($thrown instanceof \NotAllowedAction, $name.' : '.$this->describeThrown($thrown));

		}

		\structure\MemberLib::clearCache();

	}

}
?>
