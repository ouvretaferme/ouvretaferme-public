<?php
namespace invoicing;

/**
 * La quantité et le prix d'une ligne de facture électronique reçue ou émise (`Line::getQuantity()`,
 * `Line::getPriceBase()`), et ce que l'écran, l'approbation partielle et le PDF en montrent.
 *
 * BT-149 est le nombre d'unités auquel le prix s'applique : 2 366 pièces à 27,48 € les 100. Les factures que
 * Ouvretaferme émettait en colis y écrivaient le contenu d'un colis, à côté du nombre de colis en quantité : 5 colis de
 * 12 kg à 2 €. Le montant de la ligne dit laquelle des deux lectures est la bonne.
 *
 * Les lignes sont construites en mémoire, sans base : la règle ne lit que quatre valeurs de la ligne, et ni le régime
 * comptable ni l'assujettissement n'y entrent.
 *
 * Lancement : dev/test package=invoicing file=LineQuantity
 */
class LineQuantityTest extends \Test {

	public function init(): void {

		// Les adresses des formulaires portent l'identifiant de la structure, et rien n'est lu en base
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX]));

	}

	/** Quantité, base du prix et lecture en colis, écrites à la main pour chaque ligne. */
	public function testTheAmountTellsHowToReadTheLine(): void {

		$cases = [
			'un prix pour 100' => [[2366.0, 100.0, 27.48, 650.18], [2366.0, 100.0, FALSE]],
			'un prix pour la quantité entière' => [[18.0, 18.0, 648.0, 648.0], [18.0, 18.0, FALSE]],
			'un prix pour 100 et une remise sur la ligne' => [[2300.0, 100.0, 5.99, 100.0], [2300.0, 100.0, FALSE]],
			'une base que l\'émetteur n\'applique pas' => [[1.0, 3.0, 18.0, 18.0], [1.0, 1.0, FALSE]],
			'5 colis de 12' => [[5.0, 12.0, 2.0, 120.0], [60.0, 1.0, TRUE]],
			'5 colis de 0,5' => [[5.0, 0.5, 10.0, 25.0], [2.5, 1.0, TRUE]],
			'7 colis de 3, au prix arrondi' => [[7.0, 3.0, 0.48, 10.0], [21.0, 1.0, TRUE]],
			'l\'avoir de 5 colis de 12' => [[-5.0, 12.0, 2.0, -120.0], [-60.0, 1.0, TRUE]],
			'une ligne gratuite' => [[5.0, 12.0, 0.0, 0.0], [5.0, 12.0, FALSE]],
			'une base de 1' => [[60.0, 1.0, 2.0, 120.0], [60.0, 1.0, FALSE]],
			'aucune base' => [[60.0, NULL, 2.0, 120.0], [60.0, 1.0, FALSE]],
			'une base nulle' => [[60.0, 0.0, 2.0, 120.0], [60.0, 1.0, FALSE]],
			'aucune quantité' => [[NULL, 12.0, 2.0, 120.0], [NULL, 1.0, FALSE]],
			'aucun prix' => [[5.0, 12.0, NULL, 120.0], [5.0, 1.0, FALSE]],
			'aucun montant' => [[5.0, 12.0, 2.0, NULL], [5.0, 1.0, FALSE]],
		];

		foreach($cases as $label => [$values, $expected]) {

			$eLine = $this->getLine(...$values);

			$this->assertEquals($expected, [$eLine->getQuantity(), $eLine->getPriceBase(), $eLine->isPackaged()], $label);

		}

	}

	/** Le prix arrondi au centime laisse un écart d'un demi-centime par unité, plus un centime : 0,31 € sur 60 unités. */
	public function testTheRoundingOfThePriceIsBounded(): void {

		$this->assertEquals([60.0, 60.0], [$this->getLine(5.0, 12.0, 2.0, 120.30)->getQuantity(), $this->getLine(5.0, 12.0, 2.0, 119.70)->getQuantity()], 'à 0,30 € de part et d\'autre, la ligne compte des colis');
		$this->assertEquals([5.0, 5.0], [$this->getLine(5.0, 12.0, 2.0, 120.32)->getQuantity(), $this->getLine(5.0, 12.0, 2.0, 119.68)->getQuantity()], 'à 0,32 €, elle est lue selon la norme');

	}

	/** Les trois endroits qui montrent les articles disent la même quantité, le même prix et la même description. */
	public function testEveryDocumentReadsTheLineTheSameWay(): void {

		$cases = [
			'un prix pour 100' => [
				$this->getLine(2366.0, 100.0, 27.48, 650.18),
				['2 366', '27,48 € pour 100'], ['236 600', 'colis'],
			],
			'un prix pour 100 pièces' => [
				$this->getLine(500.0, 100.0, 10.70, 53.50, ['unitCodeQuantity' => 'C62']),
				['500 p.', '10,70 € pour 100 p.'], ['50 000', 'colis'],
			],
			'des colis' => [
				$this->getLine(5.0, 12.0, 2.0, 120.0, ['unitCodeQuantity' => 'KGM']),
				['5 colis de 12 kg', '60 kg', '2,00 € / kg'], ['pour 12'],
			],
			'des unités, décrites en colis' => [
				$this->getLine(60.0, 1.0, 2.0, 120.0, ['unitCodeQuantity' => 'KGM', 'description' => '5 colis de 12 kg']),
				['5 colis de 12 kg', '60 kg', '2,00 € / kg'], [],
			],
			'une facture sans détail' => [
				$this->getLine(NULL, NULL, NULL, 120.0),
				['Article', '120,00 €'], ['?', 'colis'],
			],
		];

		foreach($cases as $label => [$eLine, $shown, $hidden]) {

			foreach($this->getTexts($eLine) as $document => $text) {

				foreach($shown as $value) {
					$this->assertTrue(str_contains($text, $value), $label.', '.$document.' : « '.$value.' » dans « '.$text.' »');
				}

				foreach($hidden as $value) {
					$this->assertFalse(str_contains($text, $value), $label.', '.$document.' : pas de « '.$value.' » dans « '.$text.' »');
				}

			}

		}

	}

	/** La description de l'émetteur (BT-154) se lit une fois, échappée, et pas quand elle répète le nom. */
	public function testTheDescriptionIsShownOnceAndEscaped(): void {

		foreach($this->getTexts($this->getLine(1.0, 1.0, 2.0, 2.0, ['description' => 'ARTICLE'])) as $document => $text) {
			$this->assertEquals(1, substr_count(mb_strtolower($text), 'article'), $document.' : le nom n\'est pas répété');
		}

		foreach($this->getTexts($this->getLine(1.0, 1.0, 2.0, 2.0, ['description' => 'Article <i>rare</i>'])) as $document => $text) {
			$this->assertEquals(1, substr_count($text, 'Article <i>rare</i>'), $document.' : la description est rendue telle que l\'émetteur l\'a écrite');
		}

	}

	private function getLine(?float $number, ?float $packaging, ?float $unitPrice, ?float $amount, array $values = []): Line {

		return new Line($values + [
			'id' => 1,
			'identifier' => '1',
			'subtype' => NULL,
			'name' => 'Article',
			'description' => '',
			'sellerIdentifier' => NULL,
			'buyerIdentifier' => NULL,
			'attributes' => [],
			'number' => $number,
			'packaging' => $packaging,
			'unitCodeQuantity' => NULL,
			'numberCode' => NULL,
			'unitPriceExcludingVat' => $unitPrice,
			'netPriceExcludingVat' => $amount,
			'vatRate' => 5.5,
			'isNotInRaw' => FALSE,
		]);

	}

	/** Le texte de la ligne, sans balises, tel que chaque document le montre : seul le corps du tableau est lu. */
	private function getTexts(Line $eLine): array {

		$cLine = new \Collection([$eLine]);
		$eInvoicing = new Invoicing([
			'id' => 1,
			'direction' => Invoicing::IN,
			'type' => 380,
			'profile' => Invoicing::FINAL,
			'hasVat' => FALSE,
			'pdpStatus' => NULL,
			'date' => '2026-12-01',
			'paymentDueDate' => NULL,
			'createdAt' => '2026-12-01 08:00:00',
			'priceExcludingVat' => 120.0,
			'vat' => 0.0,
			'vatByRate' => [],
			'priceIncludingVat' => 120.0,
			'netPriceIncludingVat' => 120.0,
			'paymentAmount' => NULL,
			'pdpPaymentAmount' => NULL,
			'paymentDepositAmount' => NULL,
			'pdpPaymentStatus' => NULL,
			'status' => Invoicing::SYNCHRONIZED,
			'depositsReference' => [],
			'allowances' => [],
			'charges' => [],
			'comment' => NULL,
			'amountDueForPayment' => 120.0,
			'buyer' => new \thirdParty\ThirdParty(),
			'seller' => new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'raw' => [],
			'paymentStatus' => NULL,
			'cPayment' => new \Collection(),
			'cEvent' => new \Collection(),
			'cLine' => $cLine,
		]);

		return [
			'écran' => $this->getText(new LineUi()->getList($eInvoicing, $cLine)),
			'approbation partielle' => $this->getText(new EventUi()->add($eInvoicing, InvoicingSetting::STATUS_APPROVED_PARTIALLY, EventLib::getPartialApprovalAmounts($eInvoicing, [$eLine['id']]))->body),
			'PDF' => $this->getText(new \ReflectionMethod(PdfUi::class, 'getLineRows')->invoke(new PdfUi(), $eInvoicing, $eLine, TRUE)),
		];

	}

	private function getText(string $html): string {

		if(preg_match_all('/<tbody>(.*?)<\/tbody>/s', $html, $matches) > 0) {
			// Le panneau d'approbation montre les articles, qui se cochent, entre deux tableaux de montants
			$html = array_find($matches[1], fn(string $body) => str_contains($body, 'name="lines[]"')) ?? array_last($matches[1]);
		}

		// Une balise sépare deux valeurs, et une espace insécable se lit comme une espace
		return trim(preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', html_entity_decode(preg_replace('/<[^>]+>/', ' ', $html), ENT_QUOTES)));

	}

}
?>
