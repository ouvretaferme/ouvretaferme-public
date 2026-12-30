<?php
namespace thirdParty;

class ThirdPartyUi {

	public function __construct() {
		\Asset::js('thirdParty', 'thirdParty.js');
		\Asset::css('company', 'company.css');
	}

	public function getThirdPartyTitle(\structure\Structure $eStructure, bool $create, string $omnibox): string {

		return \main\DesignUi::getPageHeader(
			s("Les tiers"),
			back: \structure\StructureUi::urlSettingsAccounting($eStructure),
			create: $create ? \main\DesignUi::getCreateButton($this->getCreateUrl(), s("Créer un tiers")) : '',
			search: $omnibox
		);

	}

	/**
	 * Le texte tapé filtre la liste par le nom ou par le compte, et les tiers qu'il désigne ouvrent leur fiche. Le tri
	 * voyage avec la recherche, sauf le tri par défaut, qui ne s'écrit pas dans l'adresse.
	 */
	public function getOmnibox(\structure\Structure $eStructure, \Search $search, bool $isAccountQuery, int $found): string {

		$name = $search->get('name');
		$role = $search->get('role');
		$sort = $search->getSort();

		$tokens = [];

		if($role !== NULL) {
			$tokens[] = [
				'group' => s("Type"),
				'value' => 'role:'.$role,
				'label' => self::getRoles()[$role],
				'url' => self::url($eStructure, $name, $sort),
			];
		}

		if($name !== '') {
			$tokens[] = [
				'group' => s("Recherche"),
				'value' => 'name:'.$name,
				'label' => $isAccountQuery ? s("Compte {value}", $name) : $name,
				'url' => self::url($eStructure, '', $sort, $role),
			];
		}

		return \main\OmniboxUi::get(
			suggestionsUrl: '/thirdParty/index:omnibox',
			suggestionsBody: ['structure' => $eStructure['id'], 'name' => $name, 'sort' => $sort ?? 'name'] + ($role === NULL ? [] : ['role' => $role]),
			tokens: $tokens,
			placeholder: s("Nom, compte 411..."),
			count: ($tokens === []) ? NULL : p("{value} tiers", "{value} tiers", $found),
			clear: ($tokens === []) ? NULL : self::url($eStructure, '', $sort),
			folded: TRUE,
			chips: [s("Type")],
			familyAside: TRUE
		);

	}

	public function getOmniboxSuggestions(\structure\Structure $eStructure, string $query, bool $isAccountQuery, string $name, ?string $role, ?string $sort, \Collection $cThirdParty): array {

		$suggestions = [];

		// En premier : Entrée prend la première proposition, et « four » doit chercher ce nom avant de proposer les fournisseurs
		if($query !== '') {
			$suggestions[] = [
				'group' => s("Recherche"),
				'value' => 'name:'.$query,
				'label' => $isAccountQuery ? s("Compte {value}", $query) : $query,
				'url' => self::url($eStructure, $query, $sort, $role),
			];
		}

		foreach(self::getRoles() as $roleCurrent => $label) {

			if($roleCurrent !== $role and ($query === '' or str_contains(toFqn($label), toFqn($query)))) {
				$suggestions[] = [
					'group' => s("Type"),
					'value' => 'role:'.$roleCurrent,
					'label' => $label,
					'url' => self::url($eStructure, $name, $sort, $roleCurrent),
				];
			}

		}

		foreach($cThirdParty as $eThirdParty) {
			$suggestions[] = [
				'group' => s("Tiers"),
				'value' => 'thirdParty:'.$eThirdParty['id'],
				'label' => $eThirdParty['name'],
				'url' => self::viewUrl($eStructure, $eThirdParty),
			] + (self::getAccountsFound($eThirdParty) === '' ? [] : ['sub' => self::getAccountsFound($eThirdParty)]);
		}

		return $suggestions;

	}

	private static function getRoles(): array {

		return [
			'customer' => s("Clients"),
			'supplier' => s("Fournisseurs"),
		];

	}

	public static function url(\structure\Structure $eStructure, string $name = '', ?string $sort = 'name', ?string $role = NULL): string {

		$query = [];

		if($role !== NULL) {
			$query['role'] = $role;
		}

		if($name !== '') {
			$query['name'] = $name;
		}

		if($sort !== NULL and $sort !== 'name') {
			$query['sort'] = $sort;
		}

		return \structure\StructureUi::urlConnected('/thirdParty/', $eStructure).($query === [] ? '' : '&'.http_build_query($query));

	}

	public function getEmpty(bool $canCreate): string {

		$buttons = '';

		if($canCreate) {
			$buttons .= '<a href="'.$this->getCreateUrl().'" class="btn btn-primary">'.s("Créer un tiers").'</a>';
		}

		return \main\DesignUi::getBlockEmpty(
			s("Aucun tiers"),
			s("Un tiers est un client ou un fournisseur que vous rattachez à vos écritures comptables."),
			$buttons
		);

	}

	private function getCreateUrl(): string {
		return self::urlCreate('list');
	}

	/** `$feesYear` est l'année de la déclaration des honoraires où le tiers a ses dernières écritures, NULL sans elle. */
	public function getViewTitle(\structure\Structure $eStructure, ThirdParty $eThirdParty, ?int $feesYear): string {

		return \main\DesignUi::getPageHeader(
			encode($eThirdParty['name']),
			back: self::url($eStructure),
			tools: ($feesYear === NULL) ? '' : '<a href="'.\fees\FeesUi::url($eStructure, $feesYear).'" class="btn btn-outline-primary">'.s("Voir la déclaration des honoraires").'</a>'
		);

	}

	/**
	 * L'origine choisit ce qui suit la création : `list` recharge la liste des tiers, `panel` referme le
	 * panneau sur le champ qui l'a ouvert et le remplit, `proof` pose le tiers sur le justificatif et revient
	 * à sa fiche. Le justificatif pré-remplit le formulaire quelle que soit l'origine.
	 */
	public static function urlCreate(string $origin, \proof\Proof $eProof = new \proof\Proof()): string {
		return \structure\StructureUi::urlConnected('/thirdParty/:create').'&origin='.$origin.($eProof->empty() ? '' : '&proof='.$eProof['id']);
	}

	public function create(\structure\Structure $eStructure, ThirdParty $eThirdParty, \proof\Proof $eProof): \Panel {

		$form = new \util\FormUi();

		$h = '';

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/thirdParty/:doCreate'), ['id' => 'journal-thirdParty-create', 'autocomplete' => 'off', 'onrender' => 'ThirdParty.focusInput();', 'write-third-party']);

		$h .= $form->asteriskInfo();

		$h .= $form->hidden('origin', GET('origin'));

		if($eProof->notEmpty()) {
			$h .= $form->hidden('proof', $eProof);
		}

		$h .= $this->getFormGroups($form, $eStructure, $eThirdParty, FALSE);

		$h .= $form->group(
			content: $form->submit(s("Créer le tiers"))
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-journal-thirdParty-create',
			title: s("Ajouter un tiers"),
			body: $h
		);

	}

	public function update(\structure\Structure $eStructure, ThirdParty $eThirdParty): \Panel {

		$form = new \util\FormUi();

		$h = '';

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/thirdParty/:doUpdate'), ['id' => 'journal-thirdParty-update', 'autocomplete' => 'off', 'write-third-party']);

		$h .= $form->asteriskInfo();

		$h .= $form->hidden('id', $eThirdParty['id']);

		$h .= $this->getFormGroups($form, $eStructure, $eThirdParty, TRUE);

		$h .= $form->group(
			content: $form->submit(s("Enregistrer"))
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-journal-thirdParty-update',
			title: s("Modifier un tiers"),
			body: $h
		);

	}

	public function extractScheme(string $address): string {
		return first(explode(':', $address));
	}

	/**
	 * La page d'un tiers, sur la forme de celle d'une facture électronique (`\invoicing\InvoicingUi::view()`) : en
	 * haut ce qui désigne le tiers et les sections qui restent à remplir, puis ses deux
	 * sections courtes l'une sous l'autre, Identité et Comptabilité, chacune dans son bloc, ses gestes en disques à droite
	 * des deux, ou après elles sous 992 px, et dessous ses adresses de
	 * facturation électronique et ses clients.
	 * Planche « planche-tiers », sections et comptes en piste B ; style des sections au tour 3,
	 * « planche-tiers-style », piste C.
	 *
	 * @param array<string, string> $thirdPartyBalanceKeys
	 */
	public function getView(\structure\Structure $eStructure, ThirdParty $eThirdParty, array $thirdPartyBalanceKeys): string {

		$eThirdParty->setQuickAttribute('structure', $eStructure['id']);

		$identity = $this->getIdentity($eStructure, $eThirdParty);
		$accounting = $this->getAccounting($eStructure, $eThirdParty, $thirdPartyBalanceKeys);

		$missing = [];
		$sections = [s("Identité") => $identity];

		// Sans comptabilité, le tiers n'a pas de section Comptabilité, ni à remplir ni à compléter
		if($eStructure->conf(\structure\Feature::class)['hasAccounting']) {
			$sections[s("Comptabilité")] = $accounting;
		}

		foreach($sections as $title => $section) {
			if($section === '') {
				$missing[] = $title;
			}
		}

		$record = $this->getRecord($eStructure, $eThirdParty, $missing);
		$actions = $this->getActions($eStructure, $eThirdParty);

		// Les deux sections ont le rang de la fiche, qu'elles suivent : sous 992 px, les gestes viennent après elles. L'une sous
		// l'autre et non côte à côte : à côté des gestes, une demi-largeur couperait les valeurs.
		$content = $record;
		$content .= '<div style="order: var(--util-layout-aside-rank-record)">';
			$content .= $identity;
			$content .= $accounting;
		$content .= '</div>';

		// Sans le droit de modifier le tiers, il n'y a pas de geste et la fiche prend toute la largeur
		$h = \main\DesignUi::getLayoutAside($content, $actions, 'md', optional: TRUE);

		$h .= $this->getElectronicAddresses($eStructure, $eThirdParty);
		$h .= $this->getCustomers($eStructure, $eThirdParty);

		return $h;

	}

	/**
	 * Le haut de la fiche : la nature et le SIREN quand ils sont remplis, puis « À compléter », qui nomme les sections
	 * sans aucune valeur. Sans rien de cela, le haut ne s'affiche pas.
	 *
	 * @param list<string> $missing
	 */
	protected function getRecord(\structure\Structure $eStructure, ThirdParty $eThirdParty, array $missing): string {

		$h = '';

		if($eThirdParty['type'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("Nature"), $this->getType($eThirdParty));
		}

		if($this->hasSiren($eThirdParty)) {
			$h .= \main\DesignUi::getRecordItem(s("SIREN"), $this->getSiren($eThirdParty));
		}

		if($missing !== []) {

			$links = array_map(fn(string $title) => $this->getUpdateLink($eThirdParty, $title), $missing);

			$h .= \main\DesignUi::getRecordItem(s("À compléter"), implode(' · ', $links));

		}

		if($h === '') {
			return '';
		}

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$h.'</ul>', fit: 'wide');

	}

	/**
	 * Les gestes sur le tiers lui-même. Ajouter une adresse et rattacher un client se font au titre de leur section quand elle a des lignes, et ici quand elle est vide, puisqu'elle ne s'affiche pas.
	 */
	protected function getActions(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		if($eThirdParty->canUpdate() === FALSE) {
			return '';
		}

		$h = \main\DesignUi::getDiscLink(s("Modifier le tiers"), 'pencil', ['href' => self::urlUpdate($eThirdParty)]);

		// Une section sans ligne ne s'affiche pas (getElectronicAddresses(), getCustomers()) : son geste d'ajout vient ici
		if($this->hasElectronicAddressSection($eStructure) and ($eThirdParty['electronicAddresses'] ?? []) === []) {
			$h .= \main\DesignUi::getDiscLink(s("Ajouter une adresse de facturation électronique"), 'plus-circle', ['href' => self::urlAddAddress($eStructure, $eThirdParty)]);
		}

		if($eThirdParty['cCustomer']->empty()) {
			$h .= \main\DesignUi::getDiscLink(s("Rattacher un client"), 'plus-circle', ['href' => self::urlAttachCustomer($eStructure, $eThirdParty)]);
		}

		if($eThirdParty->canDelete() and $eThirdParty->acceptDelete()) {
			$h .= \main\DesignUi::getDiscLink(s("Supprimer le tiers"), 'trash', [
				'data-ajax' => \structure\StructureUi::urlConnected('/thirdParty/:doDelete', $eStructure),
				'post-id' => $eThirdParty['id'],
				'data-confirm' => s("Supprimer ce tiers ?"),
			]);
		}

		return '<div class="util-record-actions util-discs">'.$h.'</div>';

	}

	protected function getIdentity(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		$h = \main\DesignUi::getRecordItem(s("Nom"), $eThirdParty->quick('name', encode($eThirdParty['name'])));

		$missing = [];

		// La nature et le SIREN remplis sont en haut de la fiche
		if($eThirdParty['type'] === NULL) {
			$missing[] = $eThirdParty->quick('type', s("Nature"));
		}

		if($this->hasSiren($eThirdParty) === FALSE) {
			$missing[] = $eThirdParty->quick('siren', s("SIREN"));
			$missing[] = $eThirdParty->quick('siret', s("SIRET"));
		}

		if($eThirdParty['legalName'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("Raison sociale"), $eThirdParty->quick('legalName', encode($eThirdParty['legalName'])));
		} else {
			$missing[] = $eThirdParty->quick('legalName', s("Raison sociale"));
		}

		// Seule une personne physique porte un nom de famille et des prénoms (ThirdParty::properties())
		if($eThirdParty['type'] === ThirdParty::NATURAL) {

			if($eThirdParty['lastName'] !== NULL or $eThirdParty['firstNames'] !== NULL) {

				$value = $eThirdParty->quick('lastName', $eThirdParty['lastName'] !== NULL ? encode($eThirdParty['lastName']) : '<span class="util-empty">'.s("Non renseigné").'</span>');
				$value .= '<div class="util-annotation">'.s("Prénoms").' '.$eThirdParty->quick('firstNames', $eThirdParty['firstNames'] !== NULL ? encode($eThirdParty['firstNames']) : '<span class="util-empty">'.s("Non renseignés").'</span>').'</div>';

				$h .= \main\DesignUi::getRecordItem(s("Nom de famille"), $value);

			} else {
				$missing[] = $eThirdParty->quick('lastName', s("Nom de famille"));
				$missing[] = $eThirdParty->quick('firstNames', s("Prénoms"));
			}

		}

		// L'adresse se saisit d'un bloc dans le formulaire du tiers, le code INSEE de sa commune d'un clic
		if($eThirdParty['legalStreet1'] !== NULL or $eThirdParty['legalStreet2'] !== NULL or $eThirdParty['legalPostcode'] !== NULL or $eThirdParty['legalCity'] !== NULL or $eThirdParty['legalCityCode'] !== NULL) {

			$value = $this->getAddress($eThirdParty);
			$value .= '<div class="util-annotation">'.s("Code INSEE").' '.$eThirdParty->quick('legalCityCode', $eThirdParty['legalCityCode'] !== NULL ? encode($eThirdParty['legalCityCode']) : '<span class="util-empty">'.s("Non renseigné").'</span>').'</div>';

			$h .= \main\DesignUi::getRecordItem(s("Adresse"), $value);

		} else {
			$missing[] = $this->getUpdateLink($eThirdParty, s("Adresse"));
		}

		if($eThirdParty['profession'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("Profession"), $eThirdParty->quick('profession', encode($eThirdParty['profession'])));
		} else {
			$missing[] = $eThirdParty->quick('profession', s("Profession"));
		}

		if($eThirdParty['country']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Pays"), $eThirdParty->quick('country', encode($eThirdParty['country']['name'])));
		} else {
			$missing[] = $eThirdParty->quick('country', s("Pays"));
		}

		if($eThirdParty['vatNumber'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("Numéro de TVA"), $eThirdParty->quick('vatNumber', encode($eThirdParty['vatNumber'])));
		} else {
			$missing[] = $eThirdParty->quick('vatNumber', s("Numéro de TVA"));
		}

		foreach(['contactName' => s("Personne à contacter"), 'contactEmail' => s("Adresse e-mail"), 'contactPhone' => s("Téléphone")] as $property => $label) {

			if($eThirdParty[$property] !== NULL) {
				$h .= \main\DesignUi::getRecordItem($label, $eThirdParty->quick($property, encode($eThirdParty[$property])));
			} else {
				$missing[] = $eThirdParty->quick($property, $label);
			}

		}

		return $this->getSection(s("Identité"), $h, $missing);

	}

	/**
	 * Les comptes fournisseur et client, puis la TVA sur les encaissements, le membre de la structure et les numéros de
	 * compte liés au tiers. Un compte garde sa rangée sans numéro quand l'écran des comptes de tiers y trouve le
	 * tiers, sur le compte général : « Voir le compte » y mène. Quand les numéros liés ne redisent que les comptes
	 * fournisseur et client, leur rangée tombe et leur libellé passe sous le numéro, vers le plan comptable.
	 *
	 * @param array<string, string> $thirdPartyBalanceKeys
	 */
	protected function getAccounting(\structure\Structure $eStructure, ThirdParty $eThirdParty, array $thirdPartyBalanceKeys): string {

		if($eStructure->conf(\structure\Feature::class)['hasAccounting'] === FALSE) {
			return '';
		}

		$h = '';
		$missing = [];

		$cAccount = $eThirdParty['cAccount'];
		$accountNumbers = array_filter([$eThirdParty['supplierAccountNumber'], $eThirdParty['customerAccountNumber']]);
		$isRedundant = ($cAccount->notEmpty() and $cAccount->find(fn(\account\Account $eAccount) => in_array($eAccount['class'], $accountNumbers, TRUE) === FALSE)->empty());

		$sides = [
			'supplierAccountNumber' => [\journal\ThirdPartyBalanceLib::SUPPLIER, s("Compte fournisseur"), s("Compte général des fournisseurs")],
			'customerAccountNumber' => [\journal\ThirdPartyBalanceLib::CUSTOMER, s("Compte client"), s("Compte général des clients")],
		];

		foreach($sides as $property => [$side, $label, $general]) {

			$key = $thirdPartyBalanceKeys[$side] ?? NULL;
			$accountNumber = $eThirdParty[$property];

			// L'écart avec « Voir le compte » tient au libellé : porté par le bouton, il décalerait la marque de la rangée quand tout tient sur une ligne
			$class = 'util-annotation'.($key === NULL ? '' : ' mb-1');

			if($accountNumber === NULL and $key === NULL) {
				$missing[] = $eThirdParty->quick($property, $label);
				continue;
			}

			if($accountNumber !== NULL) {

				$value = $eThirdParty->quick($property, $this->getAccountBadge($accountNumber));

				// Seul un numéro que le plan comptable porte a un libellé à montrer
				if($isRedundant) {

					$eAccount = $cAccount->find(fn(\account\Account $eAccount) => $eAccount['class'] === $accountNumber)->first() ?? new \account\Account();

					if($eAccount->notEmpty()) {
						$value .= '<div class="'.$class.'">'.$this->getAccountLink($eAccount, encode($eAccount['description'])).'</div>';
					}

				}

			} else {
				$value = $eThirdParty->quick($property, $this->getAccountBadge(ThirdParty::ACCOUNT_NUMBER_PREFIXES[$property]));
				$value .= '<div class="'.$class.'">'.$general.'</div>';
			}

			// Dans la valeur et non en geste de la rangée, qui au téléphone passerait sous le libellé
			$value .= ($key === NULL) ? '' : ' <div><a href="'.\journal\ThirdPartyBalanceUi::urlFiltered($eStructure, $side, \journal\ThirdPartyBalanceLib::VIEW_BALANCE, ['thirdParty' => $key], $eStructure['eFinancialYear']).'" class="btn btn-sm btn-outline-primary">'.s("Voir le compte").'</a></div>';

			$h .= \main\DesignUi::getRecordItem($label, $value);

		}

		$h .= \main\DesignUi::getRecordItem(s("TVA sur les encaissements"), $eThirdParty->quick('hasSupplierVatOnPayment', $eThirdParty['hasSupplierVatOnPayment'] ? s("Oui") : s("Non")));

		// Un tiers membre de la structure est rare : la rangée ne s'affiche que remplie, et le formulaire du tiers garde le champ
		if($eThirdParty['user']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Membre de la structure"), $eThirdParty->quick('user', \user\UserUi::name($eThirdParty['user'])));
		}

		if($cAccount->notEmpty() and $isRedundant === FALSE) {
			$h .= \main\DesignUi::getRecordItem(s("Numéros de compte liés"), $this->getAccounts($eStructure, $eThirdParty));
		}

		return $this->getSection(s("Comptabilité"), $h, $missing);

	}

	protected function getAccounts(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		$h = '';

		foreach($eThirdParty['cAccount'] as $eAccount) {

			$h .= '<div>';

				$h .= $this->getAccountLink($eAccount, encode($eAccount['class']));
				$h .= ' <span class="util-annotation">'.encode($eAccount['description']).'</span>';

				if(\account\AccountLabelLib::isFromClass($eAccount['class'], \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS)) {
					// Au livre des recettes, le compte courant d'associés se lit dans sa section, pas au grand livre
					$url = $eStructure['eFinancialYear']->isCashReceipts() ?
						\journal\CashReceiptsBookUi::url($eStructure, \journal\CashReceiptsBookLib::OTHERS, 'thirdParty='.$eThirdParty['id']) :
						\structure\StructureUi::urlJournal($eStructure).'/grand-livre?accountLabel='.$eAccount['class'].'&thirdParty='.$eThirdParty['id'];
					$h .= ' <a href="'.$url.'" class="btn btn-xs btn-outline-primary">'.s("Voir le compte courant d'associés").'</a>';
				}

			$h .= '</div>';

		}

		return $h;

	}

	protected function getAccountLink(\account\Account $eAccount, string $label): string {
		return '<a href="'.\structure\StructureUi::urlConnected('/account/').'&classPrefix='.encode($eAccount['class']).'">'.$label.'</a>';
	}

	/**
	 * Une section courte de la fiche, son titre au-dessus de son bloc : ses rangées remplies, puis « Non renseigné », qui liste les champs
	 * vides, chacun modifiable d'un clic, sans le gras des valeurs mais à leur encre. Une section sans aucune valeur ne s'affiche pas : le haut de la fiche la nomme.
	 *
	 * @param list<string> $missing
	 */
	protected function getSection(string $title, string $items, array $missing): string {

		if($items === '') {
			return '';
		}

		if($missing !== []) {
			$items .= \main\DesignUi::getRecordItem(s("Non renseigné"), '<span class="util-empty color-text">'.implode(' · ', $missing).'</span>');
		}

		// Le titre au-dessus de son bloc
		$h = '<div>';

			$h .= \main\DesignUi::getTitle('h3', $title, class: 'mt-2');

			$h .= \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', fit: 'wide');

		$h .= '</div>';

		return $h;

	}

	protected function getAccountBadge(string $accountNumber): string {
		return '<span class="badge badge-reference">'.encode($accountNumber).'</span>';
	}

	protected function getType(ThirdParty $eThirdParty): string {
		return $eThirdParty->quick('type', self::p('type')->values[$eThirdParty['type']]);
	}

	protected function hasSiren(ThirdParty $eThirdParty): bool {
		return ($eThirdParty['siren'] !== NULL or $eThirdParty['siret'] !== NULL);
	}

	// Le SIRET contient le SIREN : une seule rangée, l'établissement sous l'entreprise, chacun modifiable à part,
	// chacun ayant sa recherche dans l'annuaire de l'administration (`PlaceUi`)
	protected function getSiren(ThirdParty $eThirdParty): string {

		$h = $eThirdParty->quick('siren', $eThirdParty['siren'] !== NULL ? \main\DesignUi::getSiren($eThirdParty['siren']) : '<span class="util-empty">'.s("Non renseigné").'</span>');
		$h .= '<div class="util-annotation">'.s("SIRET").' '.$eThirdParty->quick('siret', $eThirdParty['siret'] !== NULL ? encode($eThirdParty['siret']) : '<span class="util-empty">'.s("Non renseigné").'</span>').'</div>';

		return $h;

	}

	protected function getAddress(ThirdParty $eThirdParty): string {

		$lines = array_filter([
			$eThirdParty['legalStreet1'],
			$eThirdParty['legalStreet2'],
			implode(' ', array_filter([$eThirdParty['legalPostcode'], $eThirdParty['legalCity']], fn(?string $value) => $value !== NULL)),
		], fn(?string $line) => $line !== NULL and $line !== '');

		if($lines === []) {
			return '<span class="util-empty">'.s("Non renseignée").'</span>';
		}

		return '<address class="mb-0">'.implode('<br/>', array_map(encode(...), $lines)).'</address>';

	}

	// Le formulaire du tiers ne s'ouvre qu'à qui peut le modifier : l'autre lit le nom seul
	protected function getUpdateLink(ThirdParty $eThirdParty, string $label): string {

		if($eThirdParty->canUpdate() === FALSE) {
			return $label;
		}

		return '<a href="'.self::urlUpdate($eThirdParty).'">'.$label.'</a>';

	}

	public static function urlUpdate(ThirdParty $eThirdParty): string {
		return \structure\StructureUi::urlConnected('/thirdParty/:update').'&id='.$eThirdParty['id'];
	}

	public static function urlAddAddress(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {
		return \structure\StructureUi::urlConnected('/thirdParty/:addAddress', $eStructure).'&id='.$eThirdParty['id'];
	}

	public static function urlAttachCustomer(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {
		return \structure\StructureUi::urlConnected('/thirdParty/:attachCustomer', $eStructure).'&id='.$eThirdParty['id'];
	}

	protected function hasElectronicAddressSection(\structure\Structure $eStructure): bool {
		return \company\CompanySetting::isInvoicingActive($eStructure);
	}

	// Une liste vide ne s'affiche pas : son geste d'ajout est un disque de la colonne de droite (getActions())
	protected function getElectronicAddresses(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		$electronicAddresses = $eThirdParty['electronicAddresses'] ?? [];

		if($this->hasElectronicAddressSection($eStructure) === FALSE or $electronicAddresses === []) {
			return '';
		}

		$canUpdate = $eThirdParty->canUpdate();

		$h = \main\DesignUi::getTitle(
			'h3',
			\Asset::image('main', 'facturation-electronique-logo.png', ['style' => 'height: 1.5rem;']).' '.s("Adresses de facturation électronique").' '.\main\DesignUi::getCounter(count($electronicAddresses)),
			$canUpdate ? '<a href="'.self::urlAddAddress($eStructure, $eThirdParty).'" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter une adresse de facturation électronique").'</a>' : '',
			'mt-2'
		);

		$h .= '<div class="stick-xs mb-2">';

			$h .= '<table class="util-table-stack util-list-cards tr-hover">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th class="" rowspan="2">'.s("Adresse").'</th>';
						$h .= '<th class="text-center" colspan="2">'.s("Factures").'</th>';
						if($canUpdate) {
							$h .= '<th class="td-min-content" rowspan="2"></th>';
						}
					$h .= '</tr>';
					$h .= '<tr>';
						$h .= '<th class="text-center">'.s("Achat").'</th>';
						$h .= '<th class="text-center">'.s("Vente").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($electronicAddresses as $electronicAddress) {

						$in = $eThirdParty['cInvoicing'][$electronicAddress][\invoicing\Invoicing::IN]['count'] ?? 0;
						$out = $eThirdParty['cInvoicing'][$electronicAddress][\invoicing\Invoicing::OUT]['count'] ?? 0;

						$inUrl = \structure\StructureUi::urlInvoicingBuy($eStructure).'?sellerElectronicAddress='.urlencode($electronicAddress);
						$outUrl = \structure\StructureUi::urlInvoicingSell($eStructure).'?buyerElectronicAddress='.urlencode($electronicAddress);

						$delete = 'data-ajax="'.\structure\StructureUi::urlConnected('/thirdParty/:doDeleteAddress', $eStructure).'" post-id="'.$eThirdParty['id'].'" post-address="'.encode($electronicAddress).'" data-confirm="'.s("Cette adresse sera supprimée, voulez-vous continuer ?").'"';

						$items = '';
						$counts = [];

						if($in > 0) {
							$items .= '<a href="'.$inUrl.'" class="dropdown-item">'.s("Voir les factures d'achat").'</a>';
							$counts[] = '<a href="'.$inUrl.'">'.p("{value} facture d'achat", "{value} factures d'achat", $in).'</a>';
						}

						if($out > 0) {
							$items .= '<a href="'.$outUrl.'" class="dropdown-item">'.s("Voir les factures de vente").'</a>';
							$counts[] = '<a href="'.$outUrl.'">'.p("{value} facture de vente", "{value} factures de vente", $out).'</a>';
						}

						if($canUpdate) {
							$items .= ($items === '' ? '' : '<div class="dropdown-divider"></div>').'<a '.$delete.' class="dropdown-item">'.s("Supprimer l'adresse").'</a>';
						}

						$h .= '<tr'.($items === '' ? '' : ' class="util-table-row-open"').'>';

							$h .= '<td class="util-list-subject">';
								$h .= encode($electronicAddress);
							$h .= '</td>';

							// La carte range ces deux cellules sous l'adresse et au bout du rang. Elles précèdent la dernière du
							// bureau, qui garde le retrait du bord (`tr > *:last-child`, reboot.css).
							if($counts !== []) {
								$h .= '<td class="util-table-stack-block util-table-stack-card-only"><div class="util-annotation">'.implode(' · ', $counts).'</div></td>';
							}

							if($items !== '') {
								$h .= '<td class="util-table-stack-action util-table-stack-card-only">'.\main\DesignUi::getGear($items, encode($electronicAddress), rowMenu: TRUE).'</td>';
							}

							$h .= '<td class="text-center util-table-stack-table-only">'.($in > 0 ? '<a href="'.$inUrl.'">'.$in.'</a>' : '-').'</td>';
							$h .= '<td class="text-center util-table-stack-table-only">'.($out > 0 ? '<a href="'.$outUrl.'">'.$out.'</a>' : '-').'</td>';

							if($canUpdate) {
								$h .= '<td class="td-min-content util-table-stack-table-only">';
									$h .= '<a '.$delete.' class="btn btn-only-icon btn-outline-primary">'.\Asset::icon('trash').'</a>';
								$h .= '</td>';
							}

						$h .= '</tr>';
					}

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	// Une liste vide ne s'affiche pas : son geste de rattachement est un disque de la colonne de droite (getActions())
	protected function getCustomers(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		$cCustomer = $eThirdParty['cCustomer'];

		if($cCustomer->empty()) {
			return '';
		}

		$canUpdate = $eThirdParty->canUpdate();

		$h = \main\DesignUi::getTitle(
			'h3',
			s("Clients liés").' '.\main\DesignUi::getCounter($cCustomer->count()),
			$canUpdate ? '<a href="'.self::urlAttachCustomer($eStructure, $eThirdParty).'" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Rattacher un autre client").'</a>' : '',
			'mt-2'
		);

		$h .= '<div class="stick-xs mb-2">';

			$h .= '<table class="util-table-stack util-list-cards tr-hover">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th class="td-min-content">'.s("Numéro").'</th>';
						$h .= '<th class="">'.s("Nom").'</th>';
						if($canUpdate) {
							$h .= '<th class="td-min-content"></th>';
						}
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cCustomer as $eCustomer) {

						// `post-third-party` et non `post-thirdParty` : l'analyseur HTML abaisse les noms d'attributs et
						// `Element.prototype.post()` (`lime.js:591`) ne remonte en camel que ce qui suit un tiret.
						$detach = 'data-ajax="/selling/customer:doUpdateThirdParty" post-id="'.$eCustomer['id'].'" post-third-party="" data-confirm="'.s("Le lien entre le client et le tiers sera supprimé, voulez-vous continuer ?").'"';

						$h .= '<tr class="util-table-row-open">';
							$h .= '<td class="td-min-content">';
								$h .= \selling\CustomerUi::getBadge($eCustomer);
							$h .= '</td>';

							// Au bout du rang dans la carte, avant la dernière cellule du bureau, comme sur les adresses
							$h .= '<td class="util-table-stack-action util-table-stack-card-only">';

								if($canUpdate) {

									$items = '<a href="'.\selling\CustomerUi::url($eCustomer).'" class="dropdown-item">'.s("Voir le client").'</a>';
									$items .= '<div class="dropdown-divider"></div>';
									$items .= '<a '.$detach.' class="dropdown-item">'.s("Détacher le client").'</a>';

									$h .= \main\DesignUi::getGear($items, encode($eCustomer->getName()), rowMenu: TRUE);

								} else {
									$h .= '<a href="'.\selling\CustomerUi::url($eCustomer).'">'.\Asset::icon('chevron-right').'</a>';
								}

							$h .= '</td>';

							// Dans la carte, le nom tient la première rangée, et la catégorie suit le numéro sur la seconde
							$h .= '<td class="util-table-stack-parts">';

								$h .= '<div class="customer-item-info util-table-stack-parts">';
									$h .= '<div class="util-table-stack-parts">';

									$h .= '<a href="'.\selling\CustomerUi::url($eCustomer).'" class="util-table-row-name util-list-subject">'.encode($eCustomer->getName()).'</a>';

									$h .= '<div class="util-annotation">';
										$h .= \selling\CustomerUi::getCategory($eCustomer);
										if($eCustomer['color']) {
											$h .= ' | '.\selling\CustomerUi::getCircle($eCustomer);
										}
									$h .= '</div>';
									$h .= '</div>';
								$h .= '</div>';

							$h .= '</td>';

							if($canUpdate) {
								$h .= '<td class="td-min-content util-table-stack-table-only">';
									$h .= '<a '.$detach.' class="btn btn-only-icon btn-outline-primary">'.\Asset::icon('trash').'</a>';
								$h .= '</td>';
							}

						$h .= '</tr>';
					}

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	protected function getFormGroups(\util\FormUi $form, \structure\Structure $eStructure, ThirdParty $eThirdParty, bool $update): string {

		// Les trois blocs de la page du tiers (getView()), dans son ordre
		$identity = $form->dynamicGroups($eThirdParty, ['legalName', 'name*', 'siret', 'siren', 'vatNumber']);

		// La création ne les construit pas (ThirdPartyLib::getPropertiesCreate()) : la déclaration des honoraires seule
		// les demande, à un tiers qui existe déjà
		if($update) {
			$identity .= $form->addressGroup(s("Adresse"), 'legal', $eThirdParty, ['country' => FALSE]);
			$identity .= $form->dynamicGroups($eThirdParty, ['legalCityCode', 'profession']);
		}

		$identity .= $form->dynamicGroups($eThirdParty, ['country']);

		$h = $form->rubricFieldset(s("Identité"), $identity);
		$h .= $form->rubricFieldset(s("Contact"), $form->dynamicGroups($eThirdParty, ['contactName', 'contactEmail', 'contactPhone']));

		if($eStructure->conf(\structure\Feature::class)['hasAccounting']) {
			$h .= $form->rubricFieldset(s("Comptabilité"), $form->dynamicGroups($eThirdParty, ['supplierAccountNumber', 'customerAccountNumber', 'user']));
		}

		return $h;

	}

	// Le rappel du tiers en tête des deux panneaux de sa fiche : les seules valeurs renseignées, chacune modifiable. Les
	// comptes fournisseur et client s'y lisent aussi quand ils manquent, pour se saisir sans quitter le panneau
	public function getPresentation(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		$eThirdParty->setQuickAttribute('structure', $eStructure['id']);

		$items = \main\DesignUi::getRecordItem(s("Nom"), $eThirdParty->quick('name', encode($eThirdParty['name'])));

		if($eThirdParty['legalName'] !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("Raison sociale"), $eThirdParty->quick('legalName', encode($eThirdParty['legalName'])));
		}

		// Le SIRET contient le SIREN : une seule ligne, l'établissement sous l'entreprise, chacun modifiable
		// à part, chacun ayant sa recherche dans l'annuaire de l'administration (`PlaceUi`)
		$siret = ($eThirdParty['siret'] === NULL) ? '' : $eThirdParty->quick('siret', encode($eThirdParty['siret']));

		if($eThirdParty['siren'] !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("SIREN"), $eThirdParty->quick('siren', \main\DesignUi::getSiren($eThirdParty['siren'])).($siret === '' ? '' : '<div class="util-annotation">'.s("SIRET").' '.$siret.'</div>'));
		} else if($siret !== '') {
			$items .= \main\DesignUi::getRecordItem(s("SIRET"), $siret);
		}

		if($eThirdParty['type'] !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("Nature"), $this->getType($eThirdParty));
		}

		// Seule une personne physique porte un nom de famille et des prénoms (ThirdParty::properties())
		if($eThirdParty['type'] === ThirdParty::NATURAL) {

			if($eThirdParty['lastName'] !== NULL) {
				$items .= \main\DesignUi::getRecordItem(s("Nom de famille"), $eThirdParty->quick('lastName', encode($eThirdParty['lastName'])));
			}

			if($eThirdParty['firstNames'] !== NULL) {
				$items .= \main\DesignUi::getRecordItem(s("Prénoms"), $eThirdParty->quick('firstNames', encode($eThirdParty['firstNames'])));
			}

		}

		if($eThirdParty['country']->notEmpty()) {
			$items .= \main\DesignUi::getRecordItem(s("Pays"), $eThirdParty->quick('country', encode($eThirdParty['country']['name'])));
		}

		if($eThirdParty['vatNumber'] !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("Numéro de TVA"), $eThirdParty->quick('vatNumber', encode($eThirdParty['vatNumber'])));
		}

		$items .= \main\DesignUi::getRecordItem(s("TVA sur les encaissements"), $eThirdParty->quick('hasSupplierVatOnPayment', $eThirdParty['hasSupplierVatOnPayment'] ? s("Oui") : s("Non")));

		if($eStructure->conf(\structure\Feature::class)['hasAccounting']) {

			foreach(['supplierAccountNumber' => s("Compte fournisseur"), 'customerAccountNumber' => s("Compte client")] as $property => $label) {
				$items .= \main\DesignUi::getRecordItem($label, $eThirdParty->quick($property, $eThirdParty[$property] !== NULL ? encode($eThirdParty[$property]) : '<span class="util-empty">'.s("Non renseigné").'</span>'));
			}

			if($eThirdParty['user']->notEmpty()) {
				$items .= \main\DesignUi::getRecordItem(s("Membre de la structure"), $eThirdParty->quick('user', \user\UserUi::name($eThirdParty['user'])));
			}

		}

		foreach(['contactName' => s("Personne à contacter"), 'contactEmail' => s("Adresse e-mail"), 'contactPhone' => s("Téléphone")] as $property => $label) {
			if($eThirdParty[$property] !== NULL) {
				$items .= \main\DesignUi::getRecordItem($label, $eThirdParty->quick($property, encode($eThirdParty[$property])));
			}
		}

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', fit: 'wide', class: 'mb-2');

	}

	public function addAddress(\structure\Structure $eStructure, ThirdParty $eThirdParty): \Panel {

		$form = new \util\FormUi();

		$h = $this->getPresentation($eStructure, $eThirdParty);

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/thirdParty/:doCreateAddress'), ['id' => 'panel-third-party-address-create', 'autocomplete' => 'off']);

		// Les deux valeurs que l'enregistrement attend se saisissent depuis l'encart qui les demande
		if($eThirdParty->acceptAddAddress() === FALSE) {

			$country = $eThirdParty->quick('country', '<a>'.s("le pays").'</a>');
			$siren = $eThirdParty->quick('siren', '<a>'.s("le numéro SIREN").'</a>');

			if($eThirdParty['siren'] !== NULL) {
				$text = s("Renseignez {value} du tiers pour enregistrer une adresse de facturation électronique.", $country);
			} else if($eThirdParty['country']->notEmpty()) {
				$text = s("Renseignez {value} du tiers pour enregistrer une adresse de facturation électronique.", $siren);
			} else {
				$text = s("Renseignez {country} et {siren} du tiers pour enregistrer une adresse de facturation électronique.", ['country' => $country, 'siren' => $siren]);
			}

			$h .= \main\DesignUi::getCallout('todo', $text);

		}

		$h .= $form->asteriskInfo();

		$h .= $form->group(
			s("Nouvelle adresse de facturation électronique"),
			$form->text('electronicAddress', NULL, ['placeholder' => $eThirdParty['siren'].'_'.s("ACHATS")])
		);

		$h .= $form->hidden('id', $eThirdParty['id']);
		$h .= $form->group(
			content: $form->submit(s("Ajouter l'adresse"), attributes: $eThirdParty->acceptAddAddress() ? [] :  ['disabled' => 'disabled', 'class' => 'btn btn-primary disabled'])
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-third-party-address-create',
			title: s("Ajouter une adresse de facturation électronique"),
			body: $h
		);
	}

	public function attachCustomer(\structure\Structure $eStructure, ThirdParty $eThirdParty): \Panel {

		$form = new \util\FormUi();

		$h = $this->getPresentation($eStructure, $eThirdParty);

		if($eThirdParty['cCustomer']->notEmpty()) {

			$h .= '<p>'.p("Le tiers {name} est rattaché au client suivant :", "Le tiers {name} est rattaché aux clients suivants :", $eThirdParty['cCustomer']->count(), ['name' => '<b>'.encode($eThirdParty['name']).'</b>']).'</p>';

			$h .= '<table>';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Numéro").'</th>';
						$h .= '<th>'.s("Nom").'</th>';
						$h .= '<th>'.s("Numéro d'identification SIRET").'</th>';
						$h .= '<th>'.s("Pays").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($eThirdParty['cCustomer'] as $eCustomer) {
						$h .= '<tr>';

							$h .= '<td>'.\selling\CustomerUi::getBadge($eCustomer).'</td>';

							$h .= '<td>';

								$h .= '<div class="customer-item-info">';
									$h .= '<div>';

									$h .= \selling\CustomerUi::link($eCustomer);

									$h .= '<div class="util-annotation">';
										$h .= \selling\CustomerUi::getCategory($eCustomer);
										if($eCustomer['color']) {
											$h .= ' | '.\selling\CustomerUi::getCircle($eCustomer);
										}
									$h .= '</div>';
								$h .= '</div>';

							$h .= '</td>';

							$h .= '<td>'.encode($eCustomer['siret']).'</td>';
							$h .= '<td>'.encode($eCustomer->getCountry()['name']).'</td>';
						$h .= '</tr>';
					}

				$h .= '</tbody>';

			$h .= '</table>';

		}

		$h .= $form->openAjax('/selling/customer:doUpdateThirdParty', ['id' => 'panel-third-party-customer-attach', 'autocomplete' => 'off']);

		$h .= $form->asteriskInfo();

		$eSale = new \selling\Sale(['structure' => $eStructure, 'type' => NULL, 'profile' => NULL]);
		$h .= $form->dynamicGroup($eSale, 'customer', function($d) use($form, $eSale) {

			$d->name = 'id';

		});

		$h .= $form->hidden('thirdParty', $eThirdParty['id']);
		$h .= $form->group(
			content: $form->submit(s("Rattacher le client"))
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-third-party-customer-attach',
			title: s("Rattacher un client à un tiers"),
			body: $h
		);
	}

	public static function list(\structure\Structure $eStructure, \Collection $cThirdParty, \Search $search): string {

		// Sans recherche, une structure sans tiers n'atteint pas la liste : son écran vide porte le geste de création
		if($cThirdParty->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucun tiers ne correspond à votre recherche"));
		}

		$count = 0;
		$financialYears = [];
		foreach($eStructure['cFinancialYear'] as $eFinancialYear) {
			if($count >= 2) {
				break;
			}
			$count++;
			$financialYears[] = $eFinancialYear['id'];
		}

		$hasAccounting = $eStructure->conf(\structure\Feature::class)['hasAccounting'];

		// Au téléphone, l'en-tête nomme les deux bords du rang, et le tri par numéro, qui n'y a pas de colonne, suit celui du
		// nom. Ces intitulés vont dans sa dernière rangée, la seule que la liste garde en cartes. Comme les cellules que
		// seule la carte montre, ils suivent la première du bureau, pour que la première et la dernière gardent le retrait des
		// bords (`tr > *:first-child` et `tr > *:last-child`, reboot.css).
		$cardHead = '<th class="util-table-stack-headed-subject util-table-stack-card-only">'.$search->linkSort('name', s("Nom")).' / '.$search->linkSort('id', s("Numéro")).'</th>';
		if($hasAccounting) {
			$cardHead .= '<th class="util-table-stack-card-only">'.s("Écritures").'</th>';
		}
		$cardHead .= '<th class="util-table-stack-card-only"></th>';

		$h = '';

		$h .= '<div class="stick-sm util-overflow-frame">';

			$h .= '<table class="util-table-stack util-table-stack-headed util-list-cards tr-hover">';

				$h .= '<thead class="thead-sticky">';
					$h .= '<tr>';
						$h .= '<th class="util-table-stack-table-only" rowspan="'.(count($financialYears) > 0 ? 2 : 1).'">';
							$label = s("#");
							$h .= ($search ? $search->linkSort('id', $label) : $label);
						$h .= '</th>';
						if(\company\CompanySetting::isInvoicingActive($eStructure)) {
							$h .= '<th class="td-min-content util-table-stack-table-only" rowspan="'.(count($financialYears) > 0 ? 2 : 1).'"></th>';
						}
						if($financialYears === []) {
							$h .= $cardHead;
						}
						$h .= '<th class="util-table-stack-table-only" rowspan="'.(count($financialYears) > 0 ? 2 : 1).'">';
							$label = s("Raison sociale");
							$h .= ($search ? $search->linkSort('legalName', $label) : $label);
						$h .= '</th>';
						$h .= '<th class="util-table-stack-table-only" rowspan="'.(count($financialYears) > 0 ? 2 : 1).'">';
							$label = s("Nom");
							$h .= ($search ? $search->linkSort('name', $label) : $label);
						$h .= '</th>';

						if($hasAccounting) {
							$h .= '<th class="text-center util-table-stack-table-only" colspan="'.(count($financialYears) + 1).'">'.s("Écritures comptables").'</th>';
						}

					$h .= '</tr>';

					if($financialYears !== []) {

						$h .= '<tr>';
							foreach($financialYears as $index => $financialYear) {
								$h .= '<th class="text-end util-table-stack-table-only">'.$eStructure['cFinancialYear']->offsetGet($financialYear)->getLabel().'</th>';
								if($index === 0) {
									$h .= $cardHead;
								}
							}
							$h .= '<th class="text-end util-table-stack-table-only">'.s("Tous").'</th>';
						$h .= '</tr>';

					}

				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cThirdParty as $eThirdParty) {

						$eThirdParty->setQuickAttribute('structure', $eStructure['id']);

						$operations = $eThirdParty['operations']['all'] ?? 0;
						$operationsUrl = NULL;

						if($operations > 0) {
							$eFinancialYear = $eStructure['cFinancialYear']->offsetGet(last($financialYears));
							$operationsUrl = \structure\StructureUi::urlJournal($eStructure, $eFinancialYear).'/livre-journal?thirdParty='.$eThirdParty['id'].'&financialYearReset=0';
						}

						$h .= '<tr>';

							$h .= '<td class="td-min-content util-table-stack-table-only">';
								$h .= '<a href="'.self::viewUrl($eStructure, $eThirdParty).'" class="btn btn-outline-number">'.$eThirdParty['id'].'</a>';
							$h .= '</td>';

							$h .= '<td class="util-table-stack-block util-table-stack-card-only">';
								$h .= '<div class="util-annotation util-text-ellipsis">'.s("#{value}", $eThirdParty['id']).($eThirdParty['legalName'] === NULL ? '' : ' · '.encode($eThirdParty['legalName'])).'</div>';
							$h .= '</td>';

							if($operationsUrl !== NULL) {
								$h .= \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('journal-text', s("Écritures"), 'secondary', attr('href', $operationsUrl)));
							}

							if(\company\CompanySetting::isInvoicingActive($eStructure)) {
								$h .= '<td class="td-min-content util-table-stack-action">';
									if(empty($eThirdParty['electronicAddresses']) === FALSE) {
										$h .= \Asset::image('main', 'facturation-electronique-logo.png', ['style' => 'height: 1.5rem;']);
									}
								$h .= '</td>';
							}

							// Au bout de la carte, le nombre de la colonne « Tous » puis le chevron. La dernière cellule porte au bureau le
							// retrait du bord : « Tous » y reste, et le CSS ne la placerait devant le chevron que par un rang chiffré.
							if($operationsUrl !== NULL) {
								$h .= '<td class="util-table-stack-action util-table-stack-action-text util-table-stack-card-only"><a href="'.$operationsUrl.'" class="btn btn-xs btn-outline-primary">'.$operations.'</a></td>';
							}

							$h .= '<td class="util-table-stack-action util-table-stack-card-only"><a href="'.self::viewUrl($eStructure, $eThirdParty).'" class="util-link-cover">'.\Asset::icon('chevron-right').'</a></td>';

							$h .= '<td class="util-table-stack-table-only">';
							$h .= $eThirdParty->quick('legalName', $eThirdParty['legalName'] !== NULL ? encode($eThirdParty['legalName']) : '<span class="undefined">'.s("Non renseignée").'</span>');
							$h .= '</td>';

							$h .= '<td class="util-list-subject">';
								$h .= $eThirdParty->quick('name', encode($eThirdParty['name']));
								if(self::getAccountsFound($eThirdParty) !== '') {
									$h .= '<div class="util-annotation">'.self::getAccountsFound($eThirdParty).'</div>';
								}
							$h .= '</td>';

							foreach($financialYears as $financialYear) {

								$eFinancialYear = $eStructure['cFinancialYear']->offsetGet($financialYear);

								$h .= '<td class="text-end t-highlight util-table-stack-table-only">';

									if(($eThirdParty['operations'][$financialYear] ?? 0) > 0) {
										$h .= '<a href="'.\structure\StructureUi::urlJournal($eStructure, $eFinancialYear).'/livre-journal?thirdParty='.$eThirdParty['id'].'">'.($eThirdParty['operations'][$financialYear] ?? 0).'</a>';
									}

								$h .= '</td>';

							}

							if($hasAccounting) {
								$h .= '<td class="text-end t-highlight util-table-stack-table-only">';
									if($operationsUrl !== NULL) {
										$h .= '<a href="'.$operationsUrl.'">'.$operations.'</a>';
									}
								$h .= '</td>';
							}

						$h .= '</tr>';

					}
				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	public static function getName(ThirdParty $eThirdParty): string {

		return $eThirdParty['name'];

	}

	/** Un tiers qui réunit de nombreux clients peut avoir autant de comptes : les trois premiers suffisent à le reconnaître. */
	private static function getAccountsFound(ThirdParty $eThirdParty): string {

		$accounts = $eThirdParty['accountsFound'] ?? [];
		$others = count($accounts) - 3;

		$h = encode(implode(', ', array_slice($accounts, 0, 3)));

		if($others > 0) {
			$h .= ' '.p("et {value} autre", "et {value} autres", $others);
		}

		return $h;

	}

	public static function viewUrl(\structure\Structure $eStructure, ThirdParty $eThirdParty): string {

		return \structure\StructureUi::urlConnected('/thirdParty/:view').'&id='.$eThirdParty['id'];

	}

	public static function getAutocomplete(\structure\Structure $eStructure, ThirdParty $eThirdParty): array {

		\Asset::css('media', 'media.css');

		$itemHtml = encode($eThirdParty['name']);

		if(self::getAccountsFound($eThirdParty) !== '') {
			$itemHtml = '<div>'.$itemHtml.'<div class="util-annotation">'.self::getAccountsFound($eThirdParty).'</div></div>';
		}

		return [
			'value' => $eThirdParty['id'],
			'structure' => $eStructure['id'],
			'itemHtml' => $itemHtml,
			'itemText' => $eThirdParty['name']
		];

	}

	public function query(\PropertyDescriber $d, \structure\Structure $eStructure, bool $multiple = FALSE, bool $show = TRUE) {

		$d->prepend = \Asset::icon('person-rolodex');
		$d->field = 'autocomplete';

		$d->placeholder ??= s("Tiers...");
		$d->multiple = $multiple;
		$d->wrapper = 'thirdParty';

		$d->autocompleteUrl = \structure\StructureUi::urlConnected('/thirdParty/:query');
		$d->autocompleteResults = function(ThirdParty $e) {
			$eStructure = \structure\Structure::getConnected();
			return self::getAutocomplete($eStructure, $e);
		};

	}

	public static function getAutocompleteCreate(\proof\Proof $eProof, string $query, string $origin): array {

		$item = \Asset::icon('plus-circle');
		$item .= '<div>'.(($query === '') ? s("Créer un tiers") : s("Créer le tiers « {value} »", encode($query))).'</div>';

		return [
			'type' => 'link',
			'link' => self::urlCreate($origin, $eProof).(($query === '') ? '' : '&name='.urlencode($query)),
			'itemHtml' => $item
		];

	}

	/**
	 * Les professions proposées à la saisie qui contiennent le texte tapé. Celle qui correspond au code NAF du tiers
	 * passe en tête, avec ce code : il ne fait que l'ordonner, rien n'est écrit tant que la structure ne choisit pas.
	 */
	public function getProfessionSuggestions(string $query, ?string $naf): array {

		$professions = [
			[s("Avocat"), '69.10Z'],
			[s("Notaire"), '69.10Z'],
			[s("Expert-comptable"), '69.20Z'],
			[s("Vétérinaire"), '75.00Z'],
			[s("Architecte"), '71.11Z'],
			[s("Formateur"), '85.59A'],
			[s("Commissaire aux comptes"), NULL],
			[s("Conseiller agricole"), NULL],
		];

		$first = [];
		$others = [];

		foreach($professions as [$profession, $professionNaf]) {

			if(str_contains(toFqn($profession), toFqn($query)) === FALSE) {
				continue;
			}

			$result = [
				'value' => $profession,
				'itemHtml' => encode($profession),
				'itemText' => $profession,
			];

			if($naf !== NULL and $professionNaf === $naf) {
				$result['itemHtml'] .= '<div class="util-annotation">'.s("Code NAF {value}", encode($naf)).'</div>';
				$first[] = $result;
			} else {
				$others[] = $result;
			}

		}

		return array_merge($first, $others);

	}

	/**
	 * Le libellé seul d'une propriété. p() prépare aussi son champ de formulaire, et la préparation
	 * du SIRET appelle \Asset::js() : une phrase qui nomme la propriété chargerait sinon le script de
	 * la recherche d'entreprise sur l'écran qui l'affiche.
	 */
	public static function getPropertyLabel(string $property): string {
		return (string)ThirdParty::model()->describer($property, self::getPropertyLabels());
	}

	private static function getPropertyLabels(): array {

		return [
			'name' => s("Nom"),
			'legalName' => s("Raison sociale"),
			'type' => s("Nature"),
			'lastName' => s("Nom de famille"),
			'firstNames' => s("Prénoms"),
			'customer' => s("Client"),
			'vatNumber' => s("Numéro de TVA intracommunautaire"),
			'supplierAccountNumber' => s("Compte fournisseur"),
			'customerAccountNumber' => s("Compte client"),
			'user' => s("Membre de la structure"),
			'hasSupplierVatOnPayment' => s("TVA sur les encaissements"),
			'siren' => s("Numéro d'immatriculation SIREN"),
			'siret' => s("Numéro d'immatriculation SIRET"),
			'country' => s("Pays"),
			'contactName' => s("Personne à contacter"),
			'contactEmail' => s("Adresse e-mail"),
			'contactPhone' => s("Téléphone"),
			'legalCityCode' => s("Code INSEE de la commune"),
			'profession' => s("Profession ou qualité"),
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = ThirdParty::model()->describer($property, self::getPropertyLabels());

		switch($property) {

			// L'avertissement se lit sous le champ, à la place d'une information de formulaire
			case 'name':
				$d->quickTitle = s("Nom du tiers");
				$d->quickTitleIsLabel = TRUE;
				$d->after = fn(\util\FormUi $form, $e) => $e->isQuick() ? \util\FormUi::info(s("Attention, ce changement sera répercuté sur toutes les opérations déjà créées")) : '';
				break;

			case 'type':
				$d->field = 'radio';
				$d->values = [
					ThirdParty::NATURAL => s("Personne physique"),
					ThirdParty::LEGAL => s("Personne morale"),
				];
				$d->required = TRUE;
				$d->quickTitle = fn(ThirdParty $e) => $e['name'];
				// Le passage en personne morale efface le nom de famille et les prénoms (ThirdPartyLib::update())
				$d->before = fn(\util\FormUi $form, ThirdParty $e) => ($e->isQuick() and ($e['lastName'] !== NULL or $e['firstNames'] !== NULL)) ? \util\FormUi::info(s("Choisir « Personne morale » effacera le nom de famille et les prénoms de ce tiers")) : '';
				break;

			case 'customer':
				$d->after = \util\FormUi::info(s("Lien entre les tiers et les clients de votre structure"));
				$d->autocompleteBody = function(\util\FormUi $form, ThirdParty $e) {
					return [
						'structure' => $e['structure']['id'] ?? POST('structure'),
						'destination' => \selling\Customer::INDIVIDUAL,
						'withAdministrative' => 1,
					];
				};
				new \selling\CustomerUi()->query($d);
				break;

			case 'country':
				$d->values = fn() => \user\Country::form();
				$d->attributes = fn(\util\FormUi $form, ThirdParty $e) => [
					'group' => is_array(\user\Country::form()),
				];
				$d->quickTitle = fn(ThirdParty $e) => $e['name'];
				break;

			// L'adresse du tiers se nomme sous le préfixe `legal` (getFormGroups()), son pays sans préfixe
			case 'siret' :
				\main\PlaceUi::querySiret($d, 'legal');
				break;

			case 'siren' :
				\main\PlaceUi::querySiren($d, 'legal');
				break;

			case 'user':
				$d->field = 'select';
				$d->values = fn(ThirdParty $e) => $e['cUser']->makeArray(function(\user\User $eUser, &$key) {
					$key = $eUser['id'];
					return \user\UserUi::name($eUser);
				});
				$d->placeholder = s("Aucun");
				$d->quickTitle = fn(ThirdParty $e) => $e['name'];
				break;

			// Un texte libre, que la déclaration des honoraires reprend : les suggestions ne font que l'écrire
			case 'profession':
				$d->field = 'autocomplete';
				$d->autocompleteTextual = TRUE;
				$d->autocompleteUrl = \structure\StructureUi::urlConnected('/thirdParty/:professionSuggestions');
				$d->autocompleteBody = fn(\util\FormUi $form, ThirdParty $e) => ['naf' => $e['naf']];
				$d->autocompleteResults = fn(string $profession) => [
					'value' => $profession,
					'itemHtml' => encode($profession),
					'itemText' => $profession,
				];
				break;

			case 'hasSupplierVatOnPayment':
				$d->field = 'yesNo';
				$d->quickTitle = fn(ThirdParty $e) => $e['name'];
				$d->after = \util\FormUi::info(s("La TVA des achats de biens à ce fournisseur est déduite au règlement de chaque facture, sauf si la facture indique une autre date ou que le fournisseur a opté pour les débits.").' '.s("Cette case est cochée à la réception d'une facture électronique de biens de ce fournisseur qui indique une TVA exigible au paiement."));
				// Le retrait laisse au règlement les factures encore à régler (ThirdPartyLib::update()) : seul lui se confirme
				$d->quickConfirm = fn(ThirdParty $e) => $e['hasSupplierVatOnPayment'] ? s("Les factures de ce fournisseur qui ne sont pas encore réglées resteront déduites à leur règlement. Les factures suivantes seront déduites à la date que chacune indique. Voulez-vous continuer ?") : NULL;
				break;

			case 'supplierAccountNumber':
			case 'customerAccountNumber':
				$d->after = fn(\util\FormUi $form, ThirdParty $e) => $e['eFinancialYearAccrual']->empty() ? \util\FormUi::info(s("Sert en comptabilité à l'engagement, et à la clôture d'une comptabilité de trésorerie.")) : '';
				$d->field = function(\util\FormUi $form, ThirdParty $e, string $property): string {

					$prefix = ThirdParty::ACCOUNT_NUMBER_PREFIXES[$property];
					[, $suffixMax] = ThirdParty::getAccountNumberSuffixRange($property);
					$accountNumber = $e->offsetExists($property) ? $e[$property] : NULL;

					return $form->text($property, $accountNumber === NULL ? NULL : substr($accountNumber, strlen($prefix)), [
						'prepend' => $prefix,
						'placeholder' => $e[$property.'Next'] === NULL ? NULL : substr($e[$property.'Next'], strlen($prefix)),
						'maxlength' => $suffixMax,
					]);

				};
				break;
		}
		return $d;

	}

}
?>
