<?php
namespace pass;

class Offer extends OfferElement {

	// Au-delà, le contenu ne liste plus les produits et les ajoute par une recherche, comme un contrat d'AMAP
	const PRODUCTS_LISTED = 10;

	// Pourquoi une boutique ne peut pas vendre l'offre en ligne (`OfferLib::getShops()`)
	const REFUSED_CARD = 'card';
	const REFUSED_PARTNER = 'partner';
	const REFUSED_WALLET = 'wallet';
	const REFUSED_METHOD = 'method';

	// Le client règle le producteur, sans dire comment : aucun mode de règlement ne le porte, la vente n'en a pas
	const DIRECT = 'direct';

	// Pourquoi une structure ne peut pas encore vendre d'abonnement (`OfferLib::getSaleLock()`) : l'engagement avec un cahier
	// actif, ou une base que la lecture n'a pas pu ouvrir
	const LOCK_ACCRUAL = 'accrual';
	const LOCK_UNREAD = 'unread';

	// Ce qui ne se livre pas n'entre pas dans une offre, ni un autre abonnement
	const PROFILES_EXCLUDED = [\product\Product::SERVICE, \product\Product::SHIPPING, \product\Product::PASS];

	/**
	 * Sans le jeton du lien d'abonnement, que les abonnements et les ventes d'un client porteraient jusque dans ses
	 * pages : `OfferLib::getByKey()` et `OfferLib::fillKey()` le demandent. `OfferElement::getSelection()` le garde.
	 */
	public static function getSelection(): array {

		return array_values(array_diff(parent::getSelection(), ['key'])) + [
			'structure' => \structure\StructureElement::getSelection(),
			'product' => ['name', 'vat', 'status']
		];

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canSelling();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	/**
	 * Une offre naît sous la fonctionnalité Abonnements, l'offre Gestion et une comptabilité qui la prend en charge
	 * (`Structure::acceptContracts()`), qui ne ferment que la naissance : ce qui est souscrit se sert jusqu'au bout.
	 */
	public function acceptCreate(): bool {

		$this->expects(['structure']);
		return $this['structure']->acceptContracts();

	}

	/**
	 * Un bien que la structure vend aux particuliers à un prix peut entrer dans une offre. La même règle que
	 * `OfferLib::filterProducts()`, sur un produit déjà lu : les deux changent ensemble (`OfferProductAccepted` les compare).
	 */
	public static function acceptProduct(\product\Product $eProduct): bool {

		$eProduct->expects(['status', 'variants', 'profile', 'private', 'privatePrice']);

		return (
			$eProduct['status'] === \product\Product::ACTIVE and
			$eProduct['variants'] === 0 and
			in_array($eProduct['profile'], self::PROFILES_EXCLUDED, TRUE) === FALSE and
			$eProduct['private'] and
			$eProduct['privatePrice'] !== NULL
		);

	}

	/**
	 * « Créer un abonnement » se propose sur ce produit. Sans l'offre Gestion ou la fonctionnalité, que juge
	 * `acceptCreate()`, le geste reste : sa page dit ce qui manque.
	 */
	public function assertCreateFrom(\product\Product $eProduct): bool {

		return (
			PassSetting::isProducerActive($this['structure']) and
			$this->canCreate() and
			self::acceptProduct($eProduct)
		);

	}

	public function acceptSubscribe(): bool {

		$this->expects(['structure', 'status']);

		return (
			$this['status'] === Offer::ACTIVE and
			$this->isOpen() and
			$this['structure']->acceptContracts()
		);

	}

	// « Modifier » : une offre archivée se réactive d'abord. Ce que le panneau change dépend des abonnements
	// (`OfferLib::getPropertiesUpdate()`).
	public function acceptUpdate(): bool {

		$this->expects(['status']);
		return ($this['status'] === Offer::ACTIVE);

	}

	/**
	 * Les livraisons (forme, nombre, rythme, dates) sont lues en direct pour décaler, fermer et renouveler les
	 * abonnements : elles ne changent plus dès qu'un abonnement a été souscrit, résilié ou terminé compris.
	 * `subscribed` est posé par `OfferLib::fillPasses()`.
	 */
	public function acceptUpdateDeliveries(): bool {

		$this->expects(['subscribed']);
		return ($this['subscribed'] === FALSE);

	}

	/**
	 * Le mode de règlement est lu à chaque livraison faite (`PassLib::debitWallet()`) et à la facture
	 * (`PassLib::getInvoiceRefusal()`) : il ne change plus dès qu'un abonnement a été souscrit, comme les livraisons.
	 */
	public function acceptUpdatePaymentMode(): bool {

		$this->expects(['subscribed']);
		return ($this['subscribed'] === FALSE);

	}

	/**
	 * Une offre archivée se réactive tant qu'un abonné neuf peut y démarrer : un nombre de livraisons toujours, une
	 * liste ou un rythme tant qu'une première livraison reste à venir dans sa période.
	 */
	public function acceptReactivate(): bool {

		$this->expects(['status']);

		return (
			$this['status'] === Offer::ARCHIVED and
			($this->isCount() or OfferLib::getStarts($this) !== [])
		);

	}

	public function assertReactivate(): bool {
		return ($this->canWrite() and $this->acceptReactivate());
	}

	/**
	 * Une offre à rythme est fermée aux nouveaux abonnés quand aucune première livraison ne tombe plus dans sa période,
	 * délai compté. Une liste de dates et un nombre de livraisons ne se ferment pas ici.
	 */
	public function isOpen(): bool {

		return (
			$this->isRhythm() === FALSE or
			OfferLib::getStarts($this) !== []
		);

	}

	/**
	 * Un client peut encore choisir une première livraison : toujours pour un nombre de livraisons, à partir du lendemain pour
	 * un rythme ou une liste. Le producteur, lui, ajoute encore un abonné pour le jour même (`isOpen()`).
	 */
	public function hasPublicStart(): bool {

		return (
			$this->isCount() or
			OfferLib::getPublicStarts($this) !== []
		);

	}

	public function assertSubscribe(): bool {
		return ($this->canWrite() and $this->acceptSubscribe());
	}

	/**
	 * « Partager le lien d'abonnement » s'ouvre tant qu'un client peut souscrire l'offre par son lien, qu'une boutique la
	 * vende ou non : le producteur n'a pas fermé ses ventes, la cagnotte ne s'y règle pas, et une première livraison reste à
	 * lui proposer. Le panneau complète lui-même ce qui manque à `acceptShare()`.
	 */
	public function acceptOpenShare(): bool {

		$this->expects([
			'structure' => ['status'],
			'paymentMode', 'sales'
		]);

		return (
			PassSetting::isProducerActive($this['structure']) and
			$this['structure']['status'] !== \structure\Structure::CLOSED and
			$this['sales'] === Offer::OPEN and
			$this->isWallet() === FALSE and
			$this->hasPublicStart() and
			$this->acceptSubscribe()
		);

	}

	public function assertOpenShare(): bool {
		return ($this->canWrite() and $this->acceptOpenShare());
	}

	/**
	 * Le lien d'abonnement s'ouvre au client : la page peut dire avec qui il s'engage, par le nom, l'adresse et le téléphone
	 * du producteur. L'un d'eux retiré suspend le lien, qui revient avec lui.
	 */
	public function acceptShare(): bool {

		$this->expects([
			'structure' => ['phone']
		]);

		return (
			$this->acceptOpenShare() and
			$this->hasShareLegal() and
			$this['structure']['phone'] !== NULL
		);

	}

	// Le nom et l'adresse du producteur, qui se complètent sur son écran des informations légales et non dans le panneau du lien
	public function hasShareLegal(): bool {

		$this->expects([
			'structure' => ['legalName', 'legalCity']
		]);

		return (
			$this['structure']['legalName'] !== NULL and
			$this['structure']->hasLegalAddress()
		);

	}

	public function assertShare(): bool {
		return ($this->canWrite() and $this->acceptShare());
	}

	// `acceptShare()` dit que l'offre peut avoir un lien, pas qu'elle en a un : sans lui, rien ne s'ouvre au client ni aux sites
	// internet du producteur
	public function acceptLink(): bool {

		$this->expects(['key']);
		return ($this['key'] !== NULL and $this->acceptShare());

	}

	// Quinze octets rendent trente caractères, la longueur exacte que la colonne fixe
	public static function getNewKey(): string {
		return bin2hex(random_bytes(15));
	}

	/**
	 * Fermer une date et la rouvrir reportent les livraisons de tous ses abonnés : le droit d'administrer la structure,
	 * comme une date de boutique (`shop\Date::canWrite()`). « Décaler » une livraison reste au rôle vente
	 * (`Delivery::canWrite()`).
	 */
	public function canCloseDate(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	// Une offre à dates, rythme ou liste : un nombre de livraisons n'a pas de date à fermer.
	public function acceptCloseDate(): bool {

		$this->expects(['status']);

		return (
			$this['status'] === Offer::ACTIVE and
			$this->isCount() === FALSE
		);

	}

	public function assertCloseDate(): bool {
		return ($this->canCloseDate() and $this->acceptCloseDate());
	}

	public function acceptReopenDate(string $date): bool {
		return $this->isClosedDate($date);
	}

	// La colonne reste vide tant qu'aucune date n'est fermée
	public function getClosedDates(): array {

		$this->expects(['closedDates']);
		return $this['closedDates'] ?? [];

	}

	public function isClosedDate(string $date): bool {
		return in_array($date, $this->getClosedDates(), TRUE);
	}

	// Les dates fermées d'aujourd'hui ou plus tard, que la console nomme sous l'offre.
	public function getClosedDatesNext(): array {
		return array_values(array_filter($this->getClosedDates(), fn(string $date) => $date >= \Clock::date()));
	}

	public function isCount(): bool {

		$this->expects(['type']);
		return ($this['type'] === Offer::COUNT);

	}

	// Réglée par la cagnotte du client : chaque livraison faite débite sa part (`PassLib::debitWallet()`)
	public function isWallet(): bool {

		$this->expects(['paymentMode']);
		return ($this['paymentMode'] === Offer::WALLET);

	}

	/** Une offre à liste de dates : l'abonné reçoit les dates restantes, à un prix au prorata qu'on peut changer. */
	public function isList(): bool {

		$this->expects(['type', 'frequency']);
		return ($this['type'] === Offer::DATES and $this['frequency'] === NULL);

	}

	public function isRhythm(): bool {

		$this->expects(['type', 'frequency']);
		return ($this['type'] === Offer::DATES and $this['frequency'] !== NULL);

	}

	public static function properties(\PropertyList $l): void {

		// Lu avant l'étape `set` : `status` est encore celui de l'offre en base
		$l->property('status')
			->addAfterCheck('reactivate', function(string $status): bool {

				$this->expects(['status']);

				return (
					$status === Offer::ARCHIVED or
					$this['status'] === Offer::ACTIVE or
					$this->acceptReactivate()
				);

			});

		// La forme (`type`, puis `frequency`) décide de ce que les champs suivants veulent dire : refusée ou absente,
		// elle n'est pas posée sur l'offre, son refus est déjà dit, et les étapes qui la lisent passent leur tour.
		// Un nombre de livraisons n'a ni rythme ni dates, « Personnaliser » n'a pas de rythme : ce qui est posté de
		// l'autre forme est oublié, le formulaire gardant les champs des deux.
		$l->property('frequency')
			->addBeforeCast('form', function(mixed &$frequency, \PropertyList $l): bool {

				$l->skipIfInvalid(['type']);

				$this->expects(['type']);

				if($this['type'] === Offer::COUNT or $frequency === '') {
					$frequency = NULL;
				}

				return TRUE;

			});

		$l->property('weekday')
			->addAfterCast('form', function(?int &$weekday, \PropertyList $l): bool {

				$l->skipIfInvalid(['type', 'frequency']);

				$this->expects(['frequency']);

				if($this['frequency'] === NULL) {
					$weekday = NULL;
				}

				return TRUE;

			})
			->addAfterCheck('expected', function(?int $weekday, \PropertyList $l): bool {

				$l->skipIfInvalid(['type', 'frequency']);

				$this->expects(['frequency']);
				return (($this['frequency'] === NULL) === ($weekday === NULL));

			});

		// Le nombre d'échéances ne vaut que pour les prochains abonnés, ceux en cours gardent le leur (`Pass.payments`). La
		// cagnotte n'a pas d'échéance, et le nombre choisi avant elle reste dans le formulaire, qui le poste. Un envoi sans ce
		// champ, d'une page ouverte avant qu'il existe, ne change rien à l'offre.
		$l->property('payments')
			->addBeforeCast('form', function(mixed &$payments, \PropertyList $l): bool {

				$l->skipIfInvalid(['paymentMode']);

				if($this->isWallet()) {
					$payments = 1;
				} else if($payments === NULL) {
					$payments = $this->exists() ? $this['payments'] : 1;
				}

				return TRUE;

			})
			->addAfterCheck('max', function(int $payments, \PropertyList $l): bool {

				$l->skipIfInvalid(['deliveries', 'price']);

				$this->expects(['deliveries', 'price']);

				return ($payments <= PaymentLib::getMax($this['deliveries'], $this['price']));

			});

		// Chaque boutique postée est relue parmi celles où l'offre peut se vendre (`OfferLib::getShops()`) : le formulaire
		// n'en propose pas d'autre, mais l'envoi se rejoue à la main. Une boutique que l'offre porte déjà y reste quand
		// elle perd la carte : l'offre n'y paraît plus (`OfferLib::getPublicByShop()`) et revient avec la carte.
		$l->property('shops')
			->addAfterCast('list', function(mixed &$shops): bool {

				$shops = is_array($shops) ? array_values(array_unique(array_map(intval(...), array_filter($shops, is_numeric(...))))) : [];
				sort($shops);

				return TRUE;

			})
			->addAfterCheck('wallet', function(array $shops, \PropertyList $l): bool {

				$l->skipIfInvalid(['paymentMode']);

				$this->expects(['paymentMode']);

				return ($shops === [] or $this['paymentMode'] !== Offer::WALLET);

			})
			->addAfterCheck('owned', function(array $shops): bool {

				if($shops === []) {
					return TRUE;
				}

				$this->expects(['structure']);

				$cShop = OfferLib::getShops($this['structure']);

				// La vérification précède l'écriture : sur une offre enregistrée, `shops` porte encore ses boutiques
				$shopsKept = $this->exists() ? $this['shops'] : [];

				foreach($shops as $shop) {

					if(
						$cShop->offsetExists($shop) === FALSE or
						(
							$cShop[$shop]['passRefused'] !== NULL and
							in_array($shop, $shopsKept, TRUE) === FALSE
						)
					) {
						return FALSE;
					}

				}

				return TRUE;

			});

		// Les dates cochées, une fois chacune et dans l'ordre : la liste se range avant d'être comptée.
		$l->property('dates')
			->replaceCast(function(mixed &$dates, \PropertyList $l): bool {

				$l->skipIfInvalid(['type', 'frequency']);

				if($this->isList() === FALSE) {
					$dates = NULL;
					return TRUE;
				}

				if(is_array($dates) === FALSE) {
					$dates = [];
				}

				$dates = array_values(array_unique(array_filter($dates, fn($date) => is_string($date) and \util\DateLib::isValid($date))));
				sort($dates);

				return TRUE;

			})
			->addAfterCheck('count', function(?array $dates, \PropertyList $l): bool {

				$l->skipIfInvalid(['type', 'frequency', 'deliveries']);

				$this->expects(['type', 'frequency', 'deliveries']);

				return (
					$this->isList() === FALSE or
					count($dates) === $this['deliveries']
				);

			})
			->addAfterCheck('future', function(?array $dates): bool {

				return (
					$dates === NULL or
					$dates === [] or
					$dates[0] >= \Clock::date()
				);

			});

		// La période et le délai d'une offre à rythme bornent la première livraison de l'abonné. Hors d'un rythme, ce
		// qui est posté est oublié.
		foreach(['startsStartAt', 'startsEndAt', 'startsDelay'] as $property) {

			$l->property($property)
				->addAfterCast('form', function(mixed &$value, \PropertyList $l): bool {

					$l->skipIfInvalid(['type', 'frequency']);

					if($this->isRhythm() === FALSE) {
						$value = NULL;
					}

					return TRUE;

				});

		}

		$l->property('startsEndAt')
			->addAfterCheck('order', function(?string $startsEndAt, \PropertyList $l): bool {

				if($startsEndAt === NULL or $l->isInvalid('startsStartAt')) {
					return TRUE;
				}

				$this->expects(['startsStartAt']);

				return ($this['startsStartAt'] === NULL or $startsEndAt >= $this['startsStartAt']);

			})
			->addAfterCheck('weekday', function(?string $startsEndAt, \PropertyList $l): bool {

				$l->skipIfInvalid(['type', 'frequency', 'weekday', 'startsStartAt']);

				if($startsEndAt === NULL) {
					return TRUE;
				}

				$this->expects(['startsStartAt']);

				if($this['startsStartAt'] === NULL) {
					return TRUE;
				}

				return (OfferLib::getRhythmDates($this, $this['startsStartAt'], 1)[0] <= $startsEndAt);

			});

		// Une offre qui naîtrait ou deviendrait close : plus aucune première livraison ne tomberait dans la période, une
		// fois le délai compté. Jugé en dernier, sur la période et le délai construits.
		$l->property('startsDelay')
			->addAfterCheck('open', function(?int $startsDelay, \PropertyList $l): bool {

				// Un refus plus haut est déjà dit, et laisse sans valeur ce que l'étape lirait
				$l->skipIfInvalid(['type', 'frequency', 'deliveries', 'weekday', 'dates', 'startsStartAt', 'startsEndAt']);

				$this->expects(['type', 'frequency', 'weekday', 'dates', 'startsStartAt', 'startsEndAt']);

				// Posé avant l'étape `set`, qui reposera la même valeur : `getStarts()` lit le délai sur l'offre.
				$this['startsDelay'] = $startsDelay;

				// Une offre qui naît n'a aucune date fermée, que `getStarts()` saute
				if($this->exists() === FALSE) {
					$this['closedDates'] = NULL;
				}

				return $this->isOpen();

			});

	}

}
?>
