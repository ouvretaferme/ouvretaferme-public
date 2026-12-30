<?php
namespace user;

class User extends UserElement {

	/**
	 * Le code de campagne lu sur le lien de création du compte (`/inscription?source=`), ou NULL : des
	 * lettres, des chiffres et des tirets, dans la longueur du schéma, rangé en minuscules pour qu'un
	 * même lien écrit de deux façons ne compte pas pour deux. Un code mal formé s'ignore sans erreur :
	 * il vient d'un lien copié ou tronqué, et la personne qui le suit crée son compte pareil.
	 */
	public static function filterSource(mixed $value): ?string {

		if(is_string($value) === FALSE) {
			return NULL;
		}

		[$min, $max] = User::model()->getPropertyRange('source');

		if(
			preg_match('/^[a-z0-9-]+$/i', $value) !== 1 or
			strlen($value) < $min or
			strlen($value) > $max
		) {
			return NULL;
		}

		return strtolower($value);

	}

	public function getName(): string {

		$this->expects(['firstName', 'lastName']);

		if($this['firstName'] === NULL) {
			return encode($this['lastName']);
		} else {
			return encode($this['firstName']).' '.encode($this['lastName']);
		}

	}

	/** Le prénom seul, pour s'adresser à quelqu'un ou le citer dans une phrase, et le nom à défaut, comme `getName()`. */
	public function getFirstName(): string {

		$this->expects(['firstName', 'lastName']);

		return encode($this['firstName'] ?? $this['lastName']);

	}

	public function isOnline(): bool {

		$eUserOnline = \user\ConnectionLib::getOnline();

		return (
			$eUserOnline->notEmpty() and
			$this->notEmpty() and
			$this->is($eUserOnline)
		);
	}

	/**
	 * Le rôle de plateforme de ce compte. Pour le compte en ligne, c'est la réponse de `ConnectionLib::isSuper()`,
	 * fausse sous tout jeton de l'API et toute clé ; pour un autre, son appartenance à l'équipe Ouvretaferme.
	 */
	public function isSuper(): bool {

		if($this->isOnline()) {
			return ConnectionLib::isSuper();
		}

		return $this->isSuperAccount();

	}

	/**
	 * Ce compte est de l'équipe Ouvretaferme, quelle que soit la requête : ce qui protège un tel compte le lit, pour
	 * que la protection tienne aussi quand le compte est en ligne sous un jeton de l'API, où il n'a pas le rôle.
	 */
	public function isSuperAccount(): bool {

		return (
			$this->exists() and
			in_array($this['id'], UserSetting::$admin)
		);

	}

	/**
	 * Un administrateur ne prend pas le compte d'un autre : ni en s'y connectant, ni en tirant son lien de
	 * réinitialisation, qui donnent le compte à qui le détient. Sur un compte administrateur, seul son
	 * titulaire fait ces gestes. En dev, où seule l'équipe se connecte, la règle tombe pour qu'un
	 * administrateur puisse éprouver un écran sous le compte d'un autre. L'e-mail d'un compte de l'équipe,
	 * qui reçoit ses codes, ne change par l'administration pour personne, son titulaire compris
	 * (`user/admin/index`) : il passe par la page de son compte, qui redemande le mot de passe.
	 */
	public function acceptAdminAccess(): bool {

		return (
			LIME_ENV === ENV_DEV or
			$this->isSuperAccount() === FALSE or
			$this->isOnline()
		);

	}

	/**
	 * Le menu en couleur ne se propose plus aux comptes à partir de l'id 100000 (décidé le 2026-11-13).
	 * Celui qui l'a déjà pris garde de quoi revenir au menu clair, et ne peut plus le reprendre ensuite.
	 */
	public function acceptUpdateNav(): bool {

		return (
			$this['id'] < 100000 or
			$this['nav'] === User::DARK
		);

	}

	public function isMember(): bool {

		$this->expects(['roleProducer', 'roleConsultant', 'roleTeacher']);

		return (
			$this->exists() and
			(
				$this['roleProducer'] or
				$this['roleConsultant'] or
				$this['roleTeacher']
			)
		);

	}

	public function isCustomer(): bool {
		return $this->isRole('roleCustomer');
	}

	public function isProducer(): bool {
		return $this->isRole('roleProducer');
	}

	public function isTeacher(): bool {
		return $this->isRole('roleTeacher');
	}

	public function isConsultant(): bool {
		return $this->isRole('roleConsultant');
	}

	protected function isRole(string $role): bool {

		$this->expects([$role]);

		return (
			$this->exists() and
			$this[$role]
		);

	}

	public function canRead(): bool {

		return (
			$this->isOnline() or
			\user\ConnectionLib::isSuper()
		);

	}

	// Sans ce canCreate(), l'inscription retomberait sur canWrite(), donc sur canRead(), et
	// demanderait d'être déjà connecté.
	public function canCreate(): bool {
		return TRUE;
	}

	public function acceptCreateAmap(): bool {

		return (
			($this->isProducer() or $this->isCustomer()) and
			\structure\StructureLib::isAmapEnabled($this)
		);

	}

	public function acceptCreateShop(): bool {

		return (
			$this->isProducer()
		);

	}

	public function acceptCreateProducer(): bool {

		return (
			$this->isProducer() or
			$this->isConsultant()
		);

	}

	public function acceptCreateCommunityEducation(): bool {

		return (
			$this->isTeacher()
		);

	}

	public function acceptCreateCommunityNetwork(): bool {

		return (
			$this->isConsultant() or
			$this->isTeacher()
		);

	}

	public function active(): bool {
		return ($this['status'] === User::ACTIVE);
	}

	public function isVerified(): bool {

		$this->expects(['email', 'verified']);

		return (
			$this['email'] !== NULL and
			$this['verified'] === TRUE
		);

	}

	public function getDeliveryAddress(): ?string {

		if($this->hasDeliveryAddress() === FALSE) {
			return NULL;
		}

		$address = $this['deliveryStreet1']."\n";
		if($this['deliveryStreet2'] !== NULL) {
			$address .= $this['deliveryStreet2']."\n";
		}
		$address .= $this['deliveryPostcode'].' '.$this['deliveryCity'];

		if(
			$this['deliveryCountry']->notEmpty() and
			$this['deliveryCountry']->isFrance() === FALSE
		) {
			$address .= "\n".Country::ask($this['deliveryCountry'])['name'];
		}

		return $address;

	}

	public function hasDeliveryAddress(): bool {
		return $this['deliveryCity'] !== NULL;
	}

	public function getInvoiceAddress(): ?string {

		if($this->hasInvoiceAddress() === FALSE) {
			return NULL;
		}

		$address = $this['invoiceStreet1']."\n";
		if($this['invoiceStreet2'] !== NULL) {
			$address .= $this['invoiceStreet2']."\n";
		}
		$address .= $this['invoicePostcode'].' '.$this['invoiceCity'];

		return $address;

	}

	/**
	 * Un nom qui porte un caractère que l'écran ne montre pas, ou qui retourne le sens d'écriture : contrôle, format
	 * (U+200B, U+202E, U+00AD, U+FEFF), remplissage d'une autre écriture (U+3164), sélecteur de variante. U+200D et
	 * U+FE0F, qui composent les émojis, ne se comptent pas.
	 */
	public static function hasNameInvisible(string $name): bool {

		if(mb_check_encoding($name, 'UTF-8') === FALSE) {
			return TRUE;
		}

		$text = preg_replace('/[\x{200D}\x{FE0F}]/u', '', $name);

		return preg_match('/[\p{Cc}\p{Cf}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u', $text) === 1;

	}

	public function hasInvoiceAddress(): bool {
		return $this['invoiceCity'] !== NULL;
	}

	public function copyDeliveryAddress(\Element $e, array &$properties = []): void {

		$e->merge([
			'deliveryStreet1' => $this['deliveryStreet1'],
			'deliveryStreet2' => $this['deliveryStreet2'],
			'deliveryPostcode' => $this['deliveryPostcode'],
			'deliveryCity' => $this['deliveryCity'],
			'deliveryCountry' => $this['deliveryCountry'],
		]);

		$properties = array_merge($properties, ['deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity', 'deliveryCountry']);

	}

	public function copyInvoiceAddress(\Element $e, array &$properties = []): void {

		$e->merge([
			'invoiceStreet1' => $this['invoiceStreet1'],
			'invoiceStreet2' => $this['invoiceStreet2'],
			'invoicePostcode' => $this['invoicePostcode'],
			'invoiceCity' => $this['invoiceCity'],
			'invoiceCountry' => $this['invoiceCountry'],
		]);

		$properties = array_merge($properties, ['invoiceStreet1', 'invoiceStreet2', 'invoicePostcode', 'invoiceCity', 'invoiceCountry']);

	}

	public function isPrivate(): bool {
		return ($this['visibility'] === User::PRIVATE);
	}

	public function isPublic(): bool {
		return ($this['visibility'] === User::PUBLIC);
	}

	public static function properties(\PropertyList $l): void {

		// Un code mal formé devient NULL au lieu d'un refus (`filterSource()`).
		$l->property('source')
			->replaceCast(function(mixed &$value): bool {
				$value = User::filterSource($value);
				return TRUE;
			});

		$l->property('email')
			->addAfterCast('lowercase', function(?string &$email) {
				if($email !== NULL) {
					$email = mb_strtolower($email);
				}
			})
			->addAfterCheck('empty', function(?string $email) {
				return ($email !== NULL);
			})
			->addAfterCheck('duplicate', function(string $email) {

				// User did not change his email address
				if(
					$this->offsetExists('email') and
					$this->offsetGet('email') === $email
				) {
					return TRUE;
				}

				// Checks that email is not already used
				return (User::model()
						->whereEmail($email)
						->exists() === FALSE);
			});

		$l->property('siret')
			->addAfterCast('format', fn(?string &$siret) => \structure\Structure::prepareSiret($this, $siret))
			->replaceCheck(fn(?string &$siret) => \structure\Structure::checkSiret($siret));

		$l->property('phone')
			->addAfterCheck('empty', function(?string $phone): bool {

				$this->expects(['visibility']);

				return (
					$this['visibility'] === User::PRIVATE or
					$phone !== NULL
				);

			})
			// Le numéro d'un administrateur reçoit le code qui suit son mot de passe : une session
			// ouverte ne le change pas, elle détournerait ce code sans avoir redonné le mot de passe
			->addAfterCheck('administrator', function(?string $phone): bool {

				if($this->isSuperAccount() === FALSE) {
					return TRUE;
				}

				return ($phone === User::model()
					->whereId($this['id'])
					->getValue('phone'));

			});

		$l->property('birthDate')
			->addAfterCheck('past', fn(?string $birthDate): bool => User::checkBirthDate($birthDate));

		$l->property('deliveryCountry')
			->replaceCheck(function($eCountry): bool {

				return (
					$eCountry->notEmpty() and
					\user\Country::model()
						->select(\user\Country::getSelection())
						->get($eCountry)
				);

			});

		$l->property('invoiceCountry')
			->replaceCheck(function(&$eCountry): bool {

				return (
					$eCountry->notEmpty() and
					\user\Country::model()
						->select(\user\Country::getSelection())
						->get($eCountry)
				);

			});

		// Le nom du compte s'affiche dans la communauté quand le membre n'a pas choisi de nom : il suit la règle des
		// caractères invisibles du nom de la communauté (\forum\Profile::hasNameInvisible()), jugée sur la valeur postée.
		$l->property('firstName')
			->addBeforeCast('invisible', fn(mixed $firstName): bool => (
				is_string($firstName) === FALSE or
				self::hasNameInvisible($firstName) === FALSE
			))
			->addAfterCast('required', function(?string $firstName): bool {

				$this->expects(['visibility']);

				return (
					$this['visibility'] == User::PRIVATE or
					$firstName !== NULL
				);

			});

		$l->property('lastName')
			->addBeforeCast('invisible', fn(mixed $lastName): bool => (
				is_string($lastName) === FALSE or
				self::hasNameInvisible($lastName) === FALSE
			));

		$l->property('legalName')
			->addAfterCast('type', function(?string &$legalName): void {

				$this->expects(['type']);

				if($this['type'] === User::PRIVATE) {
					$legalName = NULL;
				}

			})
			->addAfterCheck('required', function(?string &$legalName): bool {

				$this->expects(['type']);

				if($this['type'] === User::PRO) {
					return ($legalName !== NULL);
				} else {
					return TRUE;
				}

			});

		$l->property('invoiceAddress')
			->addAfterCheck('empty', fn() => \user\User::buildAddress('invoice', $this));

		$l->property('deliveryAddress')
			->addAfterCheck('empty', fn() => \user\User::buildAddress('delivery', $this));

		$l->property('deliveryAddressMandatory')
			->replaceCheck(function(): bool {

				return (
					$this['deliveryStreet1'] !== NULL and
					$this['deliveryPostcode'] !== NULL and
					$this['deliveryCity'] !== NULL
				);

			});

		$l->property('roleProducer')
			->replaceCheck(function(bool $status) {

				if(
					$status === FALSE and
					\structure\StructureLib::countByUser($this) > 0 and
					User::model()
						->whereRoleTeacher(FALSE)
						->whereRoleConsultant(FALSE)
						->exists($this)
				) {
					User::fail('role.check');
				}

			});

		$l->property('roleConsultant')
			->replaceCheck(function(bool $status) {

				if(
					$status === FALSE and
					\structure\StructureLib::countByUser($this) > 0 and
					User::model()
						->whereRoleTeacher(FALSE)
						->whereRoleProducer(FALSE)
						->exists($this)
				) {
					User::fail('role.check');
				}

			});

		$l->property('roleTeacher')
			->replaceCheck(function(bool $status) {

				if(
					$status === FALSE and
					\structure\StructureLib::countByUser($this) > 0 and
					User::model()
						->whereRoleProducer(FALSE)
						->whereRoleConsultant(FALSE)
						->exists($this)
				) {
					User::fail('role.check');
				}

			});

	}

	/**
	 * Une date de naissance n'est pas à venir. Lue aussi par les inscriptions aux formations, qui
	 * écrivent sur le compte la date qu'elles reçoivent : elles ne doivent pas y poser ce que le
	 * panneau du compte refuserait.
	 */
	public static function checkBirthDate(?string $birthDate): bool {

		return (
			$birthDate === NULL or
			$birthDate < \Clock::date()
		);

	}

	public function build(array $properties, array $input, \PropertyList $l = new \PropertyList()): void {

		$emailKey = array_search('email', $properties);

		if($emailKey !== FALSE) {
			$this->buildEmail($input);
			unset($properties[$emailKey]);
		}

		self::propertyAddress('delivery', $properties, $l);
		self::propertyAddress('invoice', $properties, $l);

		parent::build($properties, $input, $l);

	}

	/**
	 * Construit l'adresse seule, hors du build() courant qui l'a retirée de sa liste : l'adresse
	 * ouvre l'authentification de base, et son identifiant de connexion la suit.
	 */
	public function buildEmail(array $input): bool {

		$this->add([
			'auth' => new UserAuth()
		]);

		$fw = new \FailWatch;

		parent::build(['email'], $input);

		if($fw->ok()) {

			$this['auth']['login'] = $this['email'];
			return TRUE;

		} else {
			return FALSE;
		}

	}

	/**
	 * Une modification peut n'écrire qu'une partie de l'adresse : `buildAddress()` juge alors l'adresse entière avec les
	 * autres parties, que l'élément porte telles qu'elles sont enregistrées. Un élément neuf n'en porte aucune.
	 * Pas de groupe de `getStandalonePropertiesUpdate()` : chaque partie est une colonne relue avec l'élément, l'adresse se
	 * juge donc entière sans que le client renvoie les parties qu'il ne change pas.
	 */
	public static function propertyAddress(string $type, array &$properties, \PropertyList $l): void {

		$address = count(array_intersect($properties, [$type.'Street1', $type.'Street2', $type.'Postcode', $type.'City']));

		if($address === 0) {
			return;
		}

		if($address < 4 and $l->for !== 'update') {
			throw new \Exception('Invalid address build');
		}

		$properties[] = $type.'Address';

	}

	public static function buildAddress(string $type, \Element $e, bool $acceptNullable = TRUE): bool {

		if($acceptNullable and $e[$type.'Street1'] === NULL and $e[$type.'Street2'] === NULL and $e[$type.'Postcode'] === NULL and $e[$type.'City'] === NULL) {
			return TRUE;
		}

		$fw = new \FailWatch();

		if($e[$type.'Street1'] === NULL) {
			$e->getModule()::fail($type.'Street1.check');
		}

		if($e[$type.'Postcode'] === NULL) {
			$e->getModule()::fail($type.'Postcode.check');
		}

		if($e[$type.'City'] === NULL) {
			$e->getModule()::fail($type.'City.check');
		}

		return $fw->ok();

	}
	
}
?>
