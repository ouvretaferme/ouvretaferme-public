<?php
namespace amap;

/**
 * Les listes du bureau au téléphone : chaque rang redisait le nom de ses colonnes, et portait sa roue.
 *
 * 1. la liste des producteurs écrivait « Livre » et « Depuis le » à chacun de ses rangs : le compte dit
 *    « distributions » lui-même, et le jour du rattachement se lit sur la fiche que le rang ouvre ;
 * 2. la liste des référents écrivait « Contrat » à chaque producteur, et posait une roue par référent : le rang
 *    ouvre le menu de la personne, et n'ouvre rien à qui n'a aucun geste.
 *
 * Décor : `SubscriptionFixtureTest`.
 *
 * Lancement : dev/test package=amap file=RowsOnPhone
 */
class RowsOnPhoneTest extends SubscriptionFixtureTest {

	public function testAProducerRowDoesNotRepeatItsColumns(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContract] = $this->scene(4);

		$eProducer = $this->producer($eContract);

		$this->connect(self::USER);

		$row = $this->document('ferme/'.$this->amap.'/producteurs')
			->querySelector('a[href="'.ProducerUi::urlSheet($eProducer).'"]')
			->closest('.util-table-row');

		$labels = [];

		foreach($row->querySelectorAll('[data-label]:not(.hide-sm-down)') as $cell) {
			$labels[] = $cell->getAttribute('data-label');
		}

		$this->assertEquals([], array_values(array_diff($labels, ['Référents'])), 'le rang d\'un producteur redit le nom de ses colonnes');
		$this->assertTrue(preg_match('/[0-9]+ distributions?/', $this->flatten($row->innerHTML)) === 1, 'le rang ne dit plus combien de distributions le producteur livre');

		$createdAt = \util\DateUi::numeric(Producer::model()->whereId($eProducer)->getValue('createdAt'), \util\DateUi::DATE);
		$sheet = $this->flatten($this->renderRoute(substr(ProducerUi::urlSheet($eProducer), 1)));

		$this->assertTrue(str_contains($sheet, 'Rattaché le '.$createdAt), 'le jour du rattachement, retiré du rang, manque à la fiche');

	}

	public function testAReferentRowOpensItsMenu(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract] = $this->scene(4);

		$this->connect(self::USER);

		ReferentLib::create(new Referent(['producer' => $this->producer($eContract), 'user' => $this->getUser($this->userEmployee)]));
		$this->forgetSeed();

		$url = 'ferme/'.$eStructureAmap['id'].'/referents';
		$document = $this->document($url);

		$this->assertEquals(1, $document->querySelectorAll('.util-table-row.util-table-row-open .util-table-row-menu')->length, 'le rang du référent n\'ouvre pas son menu');
		$this->assertEquals(0, $document->querySelectorAll('[data-label="Contrat"]')->length, 'chaque producteur redit « Contrat »');

	}

	private function document(string $path): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString($this->renderRoute($path), LIBXML_NOERROR);
	}

}
