<?php
namespace asset;

/**
 * Un 757 rattaché depuis le panneau pendant une vente depuis la fiche n'écrit pas un second produit de cession.
 *
 * Le panneau juge le rattachement sur la fiche lue avant la transaction : une vente lancée en même temps passe
 * aussi. Le cas rejoue l'entrelacement sur une seule connexion : le rattachement est construit, la vente passe,
 * puis le rattachement s'écrit, comme le ferait la seconde requête après avoir attendu le COMMIT de la première.
 * Sur une seule connexion, une lecture simple voit aussi ce qui vient d'être écrit : le cas prouve que la garde
 * relit avant d'écrire, pas qu'elle attend le verrou. Les sorties et les ventes lancées ensemble, dont le refus
 * annule par `rollBack()`, sont dans `SaleRollBackTest`.
 *
 * Lancement : dev/test package=asset file=DisposalConcurrent
 */
class DisposalConcurrentTest extends SaleFixtureTest {

	/** Le 757 rattaché depuis le panneau, jugé avant qu'une vente depuis la fiche n'écrive le sien. */
	public function testAttachedWhileSold(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		// Sur les encaissements, la vente n'est pas écrite d'office depuis la fiche, et le panneau accepte le 757
		$this->setVatChargeability(\structure\Configuration::CASH);

		$eAsset = $this->createAsset();

		AssetLib::disposeFromInput($eAsset, $this->input(), sale: FALSE);

		$eOperation = new \journal\Operation([
			'financialYear' => $this->eFinancialYear(),
			'accountNumber' => '757',
			'accountLabel' => \account\AccountLabelLib::pad('757'),
			'date' => self::ENDED_DATE,
			'occurredAt' => self::ENDED_DATE,
			'description' => 'Vente saisie depuis la banque',
			'amount' => self::AMOUNT,
			'type' => \journal\Operation::CREDIT,
			'vatRate' => self::VAT_RATE,
			'vatRule' => \journal\Operation::VAT_STD_COLLECTED,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_CASHFLOW),
		]);

		// Hors build() : seule la saisie construit `vatRule`, et le cas pose la ligne que le panneau rattache
		\journal\Operation::model()->insert($eOperation);

		$fw = new \FailWatch();

		$eOperationAsset = new \journal\OperationAsset();
		$eOperationAsset->build(['mode', 'asset', 'operation', 'amount'], [
			'mode' => \journal\OperationAsset::DISPOSAL,
			'asset' => $eAsset['id'],
			'operation' => $eOperation['id'],
			'amount' => (string)$eOperation['amount'],
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('rattachement refusé avant la vente : '.json_encode($fw->get())));

		AssetLib::sell(AssetLib::getById($eAsset['id']), ['vatRate' => (string)self::VAT_RATE]);

		$this->assertEquals(1, AssetLib::getDisposalProducts($eAsset)->count(), 'la vente depuis la fiche écrit son produit');

		$this->assertEquals('journal\\OperationAsset::operation.alreadySold', $this->getRefusal(fn() => AssetLib::attach($eOperationAsset)), 'le rattachement jugé avant la vente est refusé');

	}

}
?>
