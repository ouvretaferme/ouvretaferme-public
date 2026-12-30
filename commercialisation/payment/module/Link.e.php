<?php
namespace payment;

class Link extends LinkElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'sale' => \selling\Sale::getSelection(),
			'invoice' => \selling\Invoice::getSelection(),
			'customer' => \selling\Customer::getSelection(),
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canSelling();

	}

	// Épinglé et non hérité : `canRead()` s'ouvre à tout compte connecté sur une ferme école
	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canWriteSelling();

	}

	public function acceptSend(): bool {

		return ($this['status'] === Link::ACTIVE and $this['sentToClientAt'] === NULL);

	}

	public function acceptDelete(): bool {

		return $this['status'] === Link::ACTIVE;

	}

	/**
	 * La page où le prestataire ramène la personne attend son avis tant que le lien n'est pas payé, même expiré ou
	 * désactivé.
	 */
	public function acceptPublicPending(): bool {

		return $this['status'] !== Link::PAID;

	}

	public function getElement(): \selling\Sale|\selling\Invoice|\selling\Customer {

			return match($this['source']) {

				Link::SALE => $this['sale'],
				Link::INVOICE => $this['invoice'],
				Link::WALLET => $this['customer'],

			};

	}

	public function getElementName(): string {

			return match($this['source']) {

				Link::SALE => \selling\SaleUi::getName($this['sale']),
				Link::INVOICE => \selling\InvoiceUi::getName($this['invoice']),
				Link::WALLET => WalletUi::getOnline(),

			};

	}
	public static function properties(\PropertyList $l): void {

		// Le lien d'une cagnotte se crée par la recharge du client (`LinkLib::createForWallet()`), sans formulaire
		$l->property('source')
			->addAfterCheck('element', fn(string $source): bool => in_array($source, [Link::SALE, Link::INVOICE], TRUE));

		$l->property('validUntil')
			->addAfterCast('expired', function(string $date): bool {

				return \Clock::date() < $date;

			});

		// La structure du lien est celle dont la page a vérifié le droit, et la facture ou la vente postée
		// peut être celle d'une autre : chacune se borne à cette structure
		$l->property('invoice')
			->addAfterCast('source', function(\selling\Invoice &$eInvoice, \PropertyList $l): bool {

				if($l->isBuilt('source') === FALSE or $this['source'] !== Link::INVOICE) {
					return TRUE;
				}

				// Une source sans facture postée n'a pas d'identifiant à relire
				if($eInvoice->empty()) {
					return FALSE;
				}

				$this->expects(['structure']);

				$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

				return (
					$eInvoice->notEmpty() and
					$eInvoice['structure']->is($this['structure']) and
					$eInvoice->acceptPaymentLink()
				);

			});

		$l->property('sale')
			->addAfterCast('source', function(\selling\Sale &$eSale, \PropertyList $l): bool {

				if($l->isBuilt('source') === FALSE or $this['source'] !== Link::SALE) {
					return TRUE;
				}

				// Une source sans vente postée n'a pas d'identifiant à relire
				if($eSale->empty()) {
					return FALSE;
				}

				$this->expects(['structure']);

				$eSale = \selling\SaleLib::getById($eSale['id']);

				if(
					$eSale->empty() or
					$eSale['structure']->is($this['structure']) === FALSE
				) {
					return FALSE;
				}

				\pass\PaymentLib::fillPaymentMode(new \Collection([$eSale]));

				return $eSale->acceptPaymentLink();

			});

		$l->property('partner')
			->addAfterCheck('connected', function(string $partner): bool {

				$this->expects(['structure']);

				return in_array($partner, LinkLib::getPartners($this['structure']));

			});

		// Sur une colonne nullable, le cast rend NULL un montant vidé, que les étapes suivantes comparent comme un nombre
		$l->property('amountIncludingVat')
			->required()
			->addAfterCast('positive', fn(float $amountIncludingVat): bool => $amountIncludingVat > 0.0)
			->addAfterCast('tooHigh', function(float $amountIncludingVat, \PropertyList $l): bool {

				if($this->acceptAmountJudged($l) === FALSE) {
					return TRUE;
				}

				// Une facture finale ne doit que son net, ses acomptes étant réglés sur leurs propres factures, et un abonnement
				// que ce que les avoirs de ses livraisons lui laissent à régler
				$missingAmount = PaymentTransactionLib::getRemainingByElement(match($this['source']) {
					Link::SALE => $this['sale'],
					Link::INVOICE => $this['invoice'],
				});

				return $amountIncludingVat <= $missingAmount;

			})
			// Le prestataire encaisse le lien sans que rien ne puisse le refuser ensuite (`PaymentTransactionLib::addCollection()`) :
			// le lien d'une souscription d'abonnement porte donc des échéances entières, ou tout ce qu'elle doit encore
			->addAfterCast('passPartial', function(float $amountIncludingVat, \PropertyList $l): bool {

				if($this->acceptAmountJudged($l) === FALSE) {
					return TRUE;
				}

				return match($this['source']) {
					Link::SALE => PaymentTransactionLib::acceptAmountAdded($this['sale'], $amountIncludingVat),
					Link::INVOICE => PaymentTransactionLib::acceptAmountAdded($this['invoice'], $amountIncludingVat),
				};

			});

	}

	/**
	 * Le montant se juge contre la vente ou la facture que nomme la source, quand son étape ne l'a pas refusée : un
	 * élément refusé n'est pas posé, et le refus dit déjà pourquoi le lien ne se crée pas.
	 */
	private function acceptAmountJudged(\PropertyList $l): bool {

		if($l->isBuilt('source') === FALSE) {
			return FALSE;
		}

		return $l->isInvalid(match($this['source']) {
			Link::SALE => 'sale',
			Link::INVOICE => 'invoice',
		}) === FALSE;

	}
}
?>
