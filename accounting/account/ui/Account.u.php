<?php
namespace account;

class AccountUi {

	public function __construct() {

		\Asset::css('company', 'company.css');
		\Asset::css('account', 'account.css');

		\Asset::js('account', 'account.js');
		\Asset::js('account', 'settings.js');

	}

	public function getManageTitle(\structure\Structure $eStructure, string $omnibox = ''): string {

		return \main\DesignUi::getPageHeader(
			s("Le plan comptable"),
			back: \structure\StructureUi::urlSettingsAccounting($eStructure),
			create: $eStructure['cFinancialYear']->notEmpty() ? \main\DesignUi::getCreateButton(\structure\StructureUi::urlConnected('/account/:create'), s("Créer un numéro de compte")) : '',
			search: $omnibox
		);

	}

	/**
	 * Le plan comptable tant que la structure n'a aucun exercice : le plan d'une structure se crée avec
	 * son premier exercice, et l'affiche porte le seul geste qui l'ouvre.
	 */
	public function getStart(\structure\Structure $eStructure): string {

		$content = '<p>'.s("Votre plan comptable sera créé avec votre premier exercice comptable. Vous pourrez ensuite y ajouter vos propres numéros de compte.").'</p>';

		return \main\DesignUi::getStartPoster(
			title: s("Créez votre premier exercice"),
			word: s("premier exercice"),
			content: $content,
			buttons: '<a href="'.\structure\StructureUi::urlConnected('/financialYear/:create', $eStructure).'" class="btn btn-primary">'.\Asset::icon('plus-circle').' '.s("Créer l'exercice comptable").'</a>'
		);

	}

	/**
	 * La recherche du plan comptable, tirée de l'adresse (`main\OmniboxUi::getFromSearch()`) : le numéro et le libellé se
	 * tapent, les filtres se posent en puces. L'exercice affiché voyage avec la recherche.
	 */
	public function getOmnibox(\Search $search, int $found): string {

		$url = \structure\StructureUi::urlConnected('/account/');
		$eFinancialYearSearch = $search->get('financialYear');

		if($eFinancialYearSearch !== NULL and $eFinancialYearSearch->notEmpty()) {
			$url .= '&financialYear='.$eFinancialYearSearch['id'];
		}

		return \main\OmniboxUi::getFromSearch(
			$search,
			self::getSearchFields(),
			$url,
			placeholder: s("Numéro, libellé..."),
			count: p("{value} compte", "{value} comptes", $found)
		);

	}

	public static function getSearchFields(): array {

		$fields = [
			[
				'name' => 'classPrefix',
				'group' => s("Numéro de compte"),
				'text' => s("Comptes {value}", '{value}'),
				'pattern' => '^[0-9A-Za-z]+$',
			],
			[
				'name' => 'description',
				'group' => s("Libellé"),
				'text' => s("Libellé contenant {value}", '{value}'),
			],
			[
				'name' => 'vatFilter',
				'group' => s("TVA"),
				'values' => ['1' => s("Avec compte de TVA")],
				'chips' => TRUE,
			],
			[
				'name' => 'customFilter',
				'group' => s("Personnalisation"),
				'values' => ['1' => s("Comptes personnalisés")],
				'chips' => TRUE,
			],
		];

		if(Account::isAncillaryWritable()) {
			$fields[] = [
				'name' => 'ancillaryFilter',
				'group' => s("Activité annexe"),
				'values' => ['1' => s("Comptes de l'activité annexe")],
				'chips' => TRUE,
			];
		}

		return $fields;

	}

	public function getTabs(\structure\Structure $eStructure, \Collection $cFinancialYear, \financialYear\FinancialYear $eFinancialYearSelected): string {

		$getArgs = $_GET;
		unset($getArgs['origin']);
		unset($getArgs['structure']);
		unset($getArgs['financialYear']);
		$h = '<div class="tabs tabs-h tabs-h-fold">';
			$h .= '<div class="tabs-item tabs-item-sticked">';

				foreach($cFinancialYear as $eFinancialYear) {

					$isSelected = $eFinancialYear->is($eFinancialYearSelected);

					$url = \structure\StructureUi::urlConnected('/account/', $eStructure).'&'.http_build_query(array_merge($getArgs, ['financialYear' => $eFinancialYear['id']]));

					$h .= '<a class="tab-item'.($isSelected ? ' selected' : '').'" data-tab="'.$eFinancialYear['id'].'" href="'.$url.'">';
						$label = '<div class="text-center">';
							$label .= s("Exercice {value}", \financialYear\FinancialYearUi::getYear($eFinancialYear));
						$label .= '</div>';
						$h .= $label;
					$h .= '</a>';

				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;
	}

	public function list(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYearSelected, \Collection $cAccount, \Collection $cJournalCode): string {

		\Asset::css('company' , 'company.css');

		$displayProductsCount = $cAccount->match(fn($eAccount) => ($eAccount['nProductPro'] ?? 0) > 0 or ($eAccount['nProductPrivate'] ?? 0) > 0);
		$displayOperationsCount = $cAccount->match(fn($eAccount) => (array_sum($eAccount['operationByFinancialYear']) ?? 0) > 0);
		$displayThirdParty = $cAccount->match(fn($eAccount) => $eAccount['thirdParty']->notEmpty() > 0);
		$displayActive = $cAccount->match(fn($eAccount) => $eAccount['custom'] === TRUE) > 0;

		\Asset::css('util', 'batch.css');
		\Asset::js('util', 'batch.js');

		// Le plan d'un exercice clos se lit sans se modifier (`Account::acceptUpdate()`) : ni sélection ni fiche
		$writable = $eFinancialYearSelected->acceptAccountingWrite();

		$h = '';

		if($eStructure['eFinancialYear']->isCashReceipts()) {

			// Les comptes que reçoit le livre (`CashReceiptsBookLib::getClasses()`), dont les apports et retraits suivent la forme juridique
			$h .= '<div class="util-block-info">';
				$h .= '<p>'.s("Votre exercice {value} est tenu avec un livre des recettes, qui reçoit les comptes suivants :", \financialYear\FinancialYearUi::getYear($eStructure['eFinancialYear'])).'</p>';
				$h .= '<ul>';
					$h .= '<li>'.s("classe {value} pour les recettes", AccountSetting::PRODUCT_ACCOUNT_CLASS).'</li>';
					$h .= '<li>'.s("classe {value} pour les dépenses", AccountSetting::CHARGE_ACCOUNT_CLASS).'</li>';
					$h .= '<li>'.s("comptes 20 à 24 pour les achats d'immobilisations").'</li>';
					if($eStructure['eFinancialYear']->isIndividual()) {
						$h .= '<li>'.s("compte {value} pour vos apports et vos retraits", AccountSetting::OWNER_S_ACCOUNT_CLASS).'</li>';
					} else if(in_array($eStructure['eFinancialYear']['legalCategory'], \cash\CashSetting::SOCIETY_LEGAL_CATEGORIES, TRUE)) {
						$h .= '<li>'.s("comptes {capital} et {associate} pour les apports et les retraits des associés", ['capital' => AccountSetting::CAPITAL_CLASS, 'associate' => AccountSetting::ASSOCIATE_ACCOUNT_CLASS]).'</li>';
					}
					$h .= '<li>'.s("comptes {loans}, {financial}, {debtors} et {creditors} pour les emprunts, les prêts, les cautions et les sommes encaissées ou payées pour un tiers", ['loans' => AccountSetting::LOANS_CLASS, 'financial' => implode(', ', AccountSetting::FINANCIAL_ASSETS_CLASSES), 'debtors' => AccountSetting::OTHER_DEBTORS_CREDITORS_ACCOUNT_SUBCLASS, 'creditors' => AccountSetting::OTHER_CREDITORS_ACCOUNT_SUBCLASS]).'</li>';
					$h .= '<li>'.s("compte {debit} pour la TVA payée, {deposit} pour un acompte de TVA et {reimburse} pour un remboursement de crédit de TVA", ['debit' => AccountSetting::VAT_DEBIT_CLASS, 'deposit' => AccountSetting::VAT_DEPOSIT_CLASS, 'reimburse' => AccountSetting::VAT_REIMBURSE_CLASS]).'</li>';
				$h .= '</ul>';
				$h .= '<p>'.s("Les dotations, les reprises et les variations de stock ne sont pas reçues, parce qu'elles ne sont ni encaissées ni payées.").'</p>';
			$h .= '</div>';

		}

		$h .= '<div class="util-overflow-frame" onrender="AccountSettings.keepScroll(this)">';

			$h .= '<table id="account-list" class="account-list tr-hover util-table-stack util-table-stack-bands util-list-cards" data-batch="#batch-journal">';

				$financialYears = $displayOperationsCount ? array_slice($eStructure['cFinancialYear']->getKeys(), 0, 2) : [];

				$h .= '<thead class="thead-sticky">';
					$h .= '<tr>';
						if($writable) {
							$h .= '<th class="td-checkbox" rowspan="2">';
								$h .= '<input type="checkbox" name="batch[]" batch-type="item" value="" oninput="AccountSettings.toggleSelection(this)"/>';
							$h .= '</th>';
						}
						$h .= '<th rowspan="2">';
							$h .= s("Numéro de compte");
						$h .= '</th>';
						$h .= '<th rowspan="2">';
							$h .= s("Libellé");
						$h .= '</th>';
						$h .= '<th rowspan="2" class="text-center">';
							$h .= s("Journal");
						$h .= '</th>';
						if($displayThirdParty) {
							$h .= '<th rowspan="2">'.s("Tiers").'</th>';
						}
						$h .= '<th colspan="2" class="text-center">';
							$h .= s("TVA");
						$h .= '</th>';

						if($displayOperationsCount) {
							$h .= '<th colspan="'.count($financialYears).'" class="text-center">';
								$h .= s("Opérations");
							$h .= '</th>';
						}

						if($displayProductsCount) {
							$h .= '<th colspan="2" class="text-center">';
								$h .= s("Produits");
							$h .= '</th>';
						}

						if($displayActive) {
							$h .= '<th rowspan="2">'.s("Activé").'</th>';
						}

					$h .= '</tr>';

					$h .= '<tr>';
						$h .= '<th>';
							$h .= s("Compte");
						$h .= '</th>';
						$h .= '<th>';
							$h .= s("Taux");
						$h .= '</th>';
						foreach($financialYears as $financialYear) {
							$h .= '<th class="'.(count($financialYears) === 2 ? 'text-end' : 'text-center').'">'.$eStructure['cFinancialYear']->offsetGet($financialYear)->getLabel().'</th>';
						}
						if($displayProductsCount) {
							$h .= '<th class="text-center">';
								$h .= s("Particulier");
							$h .= '</th>';
							$h .= '<th class="text-center">';
								$h .= s("Pro");
							$h .= '</th>';
						}
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody'.($writable ? ' '.\main\DesignUi::getListPress() : '').'>';

				foreach($cAccount as $eAccount) {

					$depth = self::getDepth($eAccount);
					$classes = [];

					if($depth === 0) {
						$classes[] = 'tr-title util-table-stack-title-inline util-table-stack-title-check';
					} else {
						$classes[] = 'account-list-row';
					}
					if($eAccount['visible'] === FALSE) {
						$classes[] = 'tr-muted tr-struck';
					}
					if($eAccount['status'] !== Account::ACTIVE) {
						$classes[] = 'tr-disabled';
					}

					$h .= '<tr id="'.self::getLineId($eAccount).'" name="account-'.$eAccount['class'].'" class="'.implode(' ', $classes).'" style="--account-depth: '.$depth.'">';

						if($writable) {
							$h .= '<td class="td-checkbox">';
								$h .= '<label>';
									$h .= '<input type="checkbox" name="batch[]" value="'.$eAccount['id'].'"oninput="AccountSettings.changeSelection(this)"/>';
								$h .= '</label>';
							$h .= '</td>';
						}

						$h .= '<td class="'.($depth === 0 ? 'util-table-stack-lead-cell' : 'util-table-stack-ahead').'">';
							if($writable) {
								$h .= '<a '.attr('href', \structure\StructureUi::urlConnected('/account/:update').'&id='.$eAccount['id']).' class="btn btn-badge btn-xs badge badge-reference account-list-number">'.encode($eAccount['class']).'</a>';
							} else {
								$h .= '<span class="badge badge-reference account-list-number">'.encode($eAccount['class']).'</span>';
							}
						$h .= '</td>';

						$h .= '<td id="'.self::getCellId($eAccount, 'description').'" class="util-list-subject">';
							$h .= $this->getDescription($eStructure, $eAccount);
							if($depth === 0) {
								$h .= $this->getTitleDetails($eStructure, $eAccount, $financialYears, $eFinancialYearSelected);
							}
						$h .= '</td>';

						$h .= '<td id="'.self::getCellId($eAccount, 'journalCode').'" class="td-min-content text-center '.($this->hasJournalCode($eAccount) ? 'util-table-stack-action' : 'util-table-stack-table-only').'">'.$this->getJournalCode($eStructure, $eAccount).'</td>';

						$cells = $this->getDetailCells($eAccount);

						if($displayThirdParty) {
							$h .= '<td '.attrs($cells['thirdParty']).'>';
								$h .= $this->getThirdPartyLink($eAccount);
							$h .= '</td>';
						}

						$h .= '<td '.attrs($cells['vatClass']).'>'.$this->getVatClass($eAccount).'</td>';

						$h .= '<td '.attrs($cells['vatRate']).'>'.$this->getVatRate($eStructure, $eAccount).'</td>';

						foreach($financialYears as $financialYear) {

							$eFinancialYear = $eStructure['cFinancialYear']->offsetGet($financialYear);
							$count = $eAccount['operationByFinancialYear'][$financialYear] ?? 0;

							$h .= '<td class="text-end t-highlight util-table-stack-table-only'.($depth === 0 ? ' font-xs' : '').'">';
								if($count > 0) {
									$h .= $this->getOperationsLink($eStructure, $eAccount, $eFinancialYear, $count);
								}
							$h .= '</td>';

						}

						if($depth > 0) {
							$h .= $this->getOperationsCell(...$this->getOperations($eStructure, $eAccount, $financialYears, $eFinancialYearSelected));
						}

						if($displayProductsCount) {
							$h .= '<td '.attrs($cells['nProductPrivate']).'>'.$this->getProductsLink($eStructure, $eAccount, 'private').'</td>';
							$h .= '<td '.attrs($cells['nProductPro']).'>'.$this->getProductsLink($eStructure, $eAccount, 'pro').'</td>';
						}

						if($displayActive) {
							// Au téléphone, « Activé » ne se lit que sur un compte qu'on peut désactiver
							$isFixed = ($eAccount['status'] === Account::ACTIVE and ($eAccount->acceptUpdateStatus() === FALSE or $this->isDisableLocked($eAccount)));

							$h .= '<td id="'.self::getCellId($eAccount, 'status').'"'.($isFixed ? ' class="util-table-stack-table-only"' : '').'>'.$this->getStatus($eAccount).'</td>';
						}

					$h .= '</tr>';
				}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		if($writable) {
			$h .= $this->getBatch($eStructure, $cJournalCode);
		}

		return $h;

	}

	/** La place d'un compte sous sa classe, qui a deux chiffres : un retrait par chiffre de plus. */
	private static function getDepth(Account $eAccount): int {
		return max(0, strlen($eAccount['class']) - 2);
	}

	/**
	 * Les attributs des cellules que le téléphone range sous le nom d'un compte. Une valeur absente ne s'y lit pas, et un
	 * point sépare chacune de la suivante : une valeur ajoutée ou retirée change donc aussi les cellules voisines. Une
	 * classe porte les siennes sous son nom (`getTitleDetails()`), et ses cellules gardent à l'ordinateur le corps de leur
	 * colonne, sous des titres plus grands.
	 */
	public function getDetailCells(Account $eAccount): array {

		$columns = [
			'thirdParty' => ['text-center', NULL],
			'vatClass' => ['t-highlight', s("TVA")],
			'vatRate' => ['text-center td-min-content t-highlight', $eAccount['vatClass'] === NULL ? s("TVA") : NULL],
			'nProductPrivate' => ['text-center t-highlight', s("Produits pour particuliers")],
			'nProductPro' => ['text-center t-highlight', s("Produits pour professionnels")],
		];

		$filled = (self::getDepth($eAccount) === 0) ? [] : array_keys(array_filter([
			'thirdParty' => $eAccount['thirdParty']->notEmpty(),
			'vatClass' => $eAccount['vatClass'] !== NULL,
			'vatRate' => ($eAccount['vatRate'] !== NULL or $this->isVatRateInherited($eAccount)),
			'nProductPrivate' => ($eAccount['nProductPrivate'] ?? 0) > 0,
			'nProductPro' => ($eAccount['nProductPro'] ?? 0) > 0,
		]));

		$cells = [];

		foreach($columns as $property => [$class, $label]) {

			$isFilled = in_array($property, $filled);

			if(self::getDepth($eAccount) === 0) {
				$class .= ' font-xs';
			}

			if($isFilled === FALSE) {
				$class .= ' util-table-stack-table-only';
			} else {
				$class .= ' util-table-stack-muted'.($property === last($filled) ? '' : ' util-table-stack-dot');
			}

			$cells[$property] = [
				'id' => self::getCellId($eAccount, $property),
				'class' => $class,
				'data-label' => $isFilled ? $label : NULL,
			];

		}

		return $cells;

	}

	/** Au téléphone, le titre d'une classe n'a pas de seconde rangée : ce que disent ses cellules s'écrit sous son nom. */
	private function getTitleDetails(\structure\Structure $eStructure, Account $eAccount, array $financialYears, \financialYear\FinancialYear $eFinancialYearSelected): string {

		$details = [];

		if($eAccount['thirdParty']->notEmpty()) {
			$details[] = $this->getThirdPartyLink($eAccount);
		}
		if($eAccount['vatClass'] !== NULL) {
			$details[] = s("TVA {value}", $this->getVatClass($eAccount));
		}
		if(($eAccount['nProductPrivate'] ?? 0) > 0) {
			$details[] = s("Produits pour particuliers {value}", $this->getProductsLink($eStructure, $eAccount, 'private'));
		}
		if(($eAccount['nProductPro'] ?? 0) > 0) {
			$details[] = s("Produits pour professionnels {value}", $this->getProductsLink($eStructure, $eAccount, 'pro'));
		}

		[$open, $others] = $this->getOperations($eStructure, $eAccount, $financialYears, $eFinancialYearSelected);
		$details = array_merge($details, $open);

		if($details === [] and $others === []) {
			return '';
		}

		return '<div class="util-annotation util-table-stack-card-only'.($details === [] ? ' hide-xs-down' : '').'">'.$this->joinDetails($details, $others).'</div>';

	}

	/** Les opérations de l'exercice dont l'onglet est ouvert, puis celles des autres exercices du tableau, avec leur année. */
	private function getOperations(\structure\Structure $eStructure, Account $eAccount, array $financialYears, \financialYear\FinancialYear $eFinancialYearSelected): array {

		$open = [];
		$others = [];

		foreach($financialYears as $financialYear) {

			$eFinancialYear = $eStructure['cFinancialYear']->offsetGet($financialYear);
			$count = $eAccount['operationByFinancialYear'][$financialYear] ?? 0;

			if($count === 0) {
				continue;
			}

			$link = $this->getOperationsLink($eStructure, $eAccount, $eFinancialYear, $count);

			if($eFinancialYear->is($eFinancialYearSelected)) {
				$open[] = p("{count} opération", "{count} opérations", $count, ['count' => $link]);
			} else {
				$others[] = p("{count} opération en {year}", "{count} opérations en {year}", $count, ['count' => $link, 'year' => $eFinancialYear->getLabel()]);
			}

		}

		return [$open, $others];

	}

	private function getOperationsCell(array $open, array $others): string {

		if($open === [] and $others === []) {
			return '';
		}

		return '<td class="util-table-stack-card-only util-table-stack-second-end util-table-stack-muted'.($open === [] ? ' hide-xs-down' : '').'">'.$this->joinDetails($open, $others).'</td>';

	}

	/** Sous 576 px, la place manque pour les opérations des autres exercices, qui se lisent sous leur onglet. */
	private function joinDetails(array $details, array $others): string {

		$h = implode(' · ', $details);

		if($others !== []) {
			$h .= '<span class="hide-xs-down">'.($details === [] ? '' : ' · ').implode(' · ', $others).'</span>';
		}

		return $h;

	}

	private function getOperationsLink(\structure\Structure $eStructure, Account $eAccount, \financialYear\FinancialYear $eFinancialYear, int $count): string {
		return '<a href="'.\structure\StructureUi::urlJournal($eStructure, $eFinancialYear).'/livre-journal?accountLabel='.$eAccount['class'].'">'.$count.'</a>';
	}

	private function getProductsLink(\structure\Structure $eStructure, Account $eAccount, string $type): string {

		$count = $eAccount[$type === 'pro' ? 'nProductPro' : 'nProductPrivate'] ?? 0;

		return '<a href="'.new \structure\StructureUi()->urlSellingProductsAll($eStructure).'?'.$type.'AccountNumber='.$eAccount['class'].'">'.($count > 0 ? $count : '').'</a>';

	}

	private function getThirdPartyLink(Account $eAccount): string {

		if($eAccount['thirdParty']->empty()) {
			return '';
		}

		return '<a href="'.\structure\StructureUi::urlConnected('/thirdParty/:view').'&id='.urlencode($eAccount['thirdParty']['id']).'">'.encode($eAccount['thirdParty']['name']).'</a>';

	}

	public static function getCellId(Account $eAccount, string $property): string {

		return match($property) {
			'description' => 'account-description-',
			'journalCode' => 'account-journal-code-',
			'vatClass' => 'account-vat-class-',
			'vatRate' => 'account-vat-rate-',
			'thirdParty' => 'account-third-party-',
			'nProductPrivate' => 'account-product-private-',
			'nProductPro' => 'account-product-pro-',
			'status' => 'account-status-',
		}.$eAccount['id'];

	}

	public static function getLineId(Account $eAccount): string {
		return 'account-'.$eAccount['id'];
	}

	public static function getPropertiesRepainted(array $propertiesChanged): array {

		$propertiesRepainted = [];

		foreach($propertiesChanged as $property) {
			$propertiesRepainted = array_merge($propertiesRepainted, match($property) {
				'vatClass' => ['vatClass', 'vatRate'],
				'incomeCategory', 'sharedIncomeCategory', 'sharedPartPercent' => ['description'],
				'status' => ['status', 'description'],
				'description', 'journalCode', 'vatRate' => [$property],
			});
		}

		return array_values(array_unique($propertiesRepainted));

	}

	public function getCell(\structure\Structure $eStructure, Account $eAccount, string $property): string {

		return match($property) {
			'description' => $this->getDescription($eStructure, $eAccount),
			'journalCode' => $this->getJournalCode($eStructure, $eAccount),
			'vatClass' => $this->getVatClass($eAccount),
			'vatRate' => $this->getVatRate($eStructure, $eAccount),
			'status' => $this->getStatus($eAccount),
		};

	}

	public function getDescription(\structure\Structure $eStructure, Account $eAccount): string {

		$h = '<div class="account-list-name">';
			if($eAccount->acceptUpdateDescription()) {
				$eAccount->setQuickAttribute('structure', $eStructure['id']);
				$eAccount->setQuickAttribute('property', 'description');
				$h .= $eAccount->quick('description', encode($eAccount['description']));
			} else {
				$h .= encode($eAccount['description']);
			}
			if($eAccount->isAncillary()) {
				$h .= '<div class="account-income-category">'.$this->getIncomeCategory($eAccount).'</div>';
			} else if($eAccount->isShared()) {
				$h .= '<div class="account-income-category">'.$this->getShared($eAccount).'</div>';
			}
			if($this->isDisableLocked($eAccount)) {
				$h .= '<div class="util-annotation">'.s("Employé en comptabilité").'</div>';
			}
		$h .= '</div>';

		return $h;

	}

	private function hasJournalCode(Account $eAccount): bool {
		return ($eAccount['visible'] and mb_strlen($eAccount['class']) > 2);
	}

	public function getJournalCode(\structure\Structure $eStructure, Account $eAccount): string {

		if($this->hasJournalCode($eAccount) === FALSE) {
			return '';
		}

		// Le plan d'un exercice clos montre encore le journal de chaque compte, sans le bouton qui le change
		if($eAccount->acceptUpdateJournalCode() === FALSE) {
			return $eAccount['journalCode']->notEmpty() ? new \journal\JournalCodeUi()->getColoredName($eAccount['journalCode']) : '';
		}

		$eAccount->setQuickAttribute('structure', $eStructure['id']);
		$eAccount->setQuickAttribute('property', 'journalCode');

		return $eAccount->quick('journalCode', $eAccount['journalCode']->notEmpty() ? new \journal\JournalCodeUi()->getColoredName($eAccount['journalCode']) : \Asset::icon('plus-circle'));

	}

	public function getVatRate(\structure\Structure $eStructure, Account $eAccount): string {

		if(strlen($eAccount['class']) < 3) {
			return '';
		}

		if($eAccount['vatRate'] !== NULL) {
			$vatRate = \util\TextUi::pc($eAccount['vatRate'], 2);
		} else if($this->isVatRateInherited($eAccount)) {
			$vatRate = '<span class="color-muted">'.\Asset::icon('magic').' ';
				$vatRate .= \util\TextUi::pc($eAccount['vatAccount?']()->fetch()['vatRate'] ?? 0, 2);
			$vatRate .= '</span>';
		} else {
			return '<span class="color-muted">'.s("N/A").'</span>';
		}

		if($eAccount->acceptUpdateVatRate()) {
			$eAccount->setQuickAttribute('structure', $eStructure['id']);
			$eAccount->setQuickAttribute('property', 'vatRate');
			return $eAccount->quick('vatRate', $vatRate);
		}

		return $vatRate;

	}

	private function isVatRateInherited(Account $eAccount): bool {
		return (strlen($eAccount['class']) >= 3 and $eAccount['vatRate'] === NULL and $eAccount['vatClass'] !== NULL);
	}

	public function getVatClass(Account $eAccount): string {

		if($eAccount['vatClass'] === NULL) {
			return '';
		}

		return '<a '.attr('onclick', 'AccountSettings.scrollTo(this)').' '.attr('data-account', $eAccount['vatClass']).'>'.encode($eAccount['vatClass']).'</a>';

	}

	private function isDisableLocked(Account $eAccount): bool {
		return ($eAccount['status'] === Account::ACTIVE and $eAccount->acceptUpdateStatus() and $eAccount->acceptDisable() === FALSE);
	}

	public function getStatus(Account $eAccount): string {

		return \util\TextUi::switch([
			'disabled' => ($eAccount->acceptUpdateStatus() === FALSE or $this->isDisableLocked($eAccount)),
			'id' => 'product-switch-'.$eAccount['id'],
			'data-ajax' => $eAccount->canWrite() ? \structure\StructureUi::urlConnected('/account/:doUpdateStatus') : NULL,
			'post-id' => $eAccount['id'],
			'post-status' => ($eAccount['status'] === Account::ACTIVE) ? Account::INACTIVE : Account::ACTIVE
		], $eAccount['status'] === Account::ACTIVE, s("Activé"), s("Désactivé"));

	}

	public function getIncomeCategory(Account $eAccount): string {

		return '<span class="badge badge-outline">'.self::getIncomeCategoriesShort()[$eAccount['incomeCategory']].'</span>';

	}

	public function getBatch(\structure\Structure $eStructure, \Collection $cJournalCode): string {

		// La barre ne coche que les comptes : la case de tête comptée avec eux fausserait leur nombre.
		$menu = '<label class="batch-item hide-md-up">'; // au téléphone, la case de tête est cachée avec la tête du tableau, d'où le CSS ne la sort pas
			$menu .= new \util\FormUi()->inputCheckbox(NULL, '1', ['class' => 'batch-all', 'oninput' => 'CheckboxField.all(document.qs(\'#account-list > tbody\'), this.checked, \'[name="batch[]"]:not(:disabled)\'); AccountSettings.changeSelection(this)']);
			$menu .= '<span>'.s("Tout sélectionner").'</span>';
		$menu .= '</label>';

		$menu .= '<a data-dropdown="top-start" class="batch-journal-code batch-item">';
			$menu .= \Asset::icon('journal-bookmark');
			$menu .= '<span style="letter-spacing: -0.2px">'.s("Journal").'</span>';
		$menu .= '</a>';

		$menu .= '<div class="dropdown-list">';

			$menu .= '<div class="dropdown-title">'.s("Changer de journal").'</div>';
			foreach($cJournalCode as $eJournalCode) {
				$menu .= '<a style="margin: 0.25rem;" data-ajax-submit="'.\structure\StructureUi::urlConnected('/account/:doUpdateJournalCollection').'" data-ajax-target="#batch-journal-form" post-journal-code="'.$eJournalCode['id'].'" class="dropdown-item">'.new \journal\JournalCodeUi()->getColoredName($eJournalCode).'</a>';
			}
			$menu .= '<a data-ajax-submit="'.\structure\StructureUi::urlConnected('/account/:doUpdateJournalCollection').'" data-ajax-target="#batch-journal-form" post-journal-code="" class="dropdown-item"><i>'.s("Pas de journal").'</i></a>';
		$menu .= '</div>';

		return \util\BatchUi::group('batch-journal', $menu, '', title: s("Pour les numéros de compte sélectionnés"));

	}
	// Le numéro affiché, et au survol le compte entier dans l'infobulle du design system. Le numéro vit dans la colonne de droite d'un tableau, souvent sur sa première ligne : la bulle s'ouvre vers la gauche et dessous.
	public function getTooltip(string $number, Account $eAccount, string $more = ''): string {
		return '<span class="util-tooltip util-tooltip-end util-tooltip-below" data-tooltip="'.encode($eAccount['class'].' '.$eAccount['description'].$more).'">'.encode($number).'</span>';
	}

	public function getAssociateDescription(\thirdParty\ThirdParty $eThirdParty): string {
		return s("Compte courant {thirdParty}", ['thirdParty' => $eThirdParty['name']]);
	}

	public static function getAssociateMissing(string $text): string {

		$h = '<div class="util-block-info">';
			$h .= '<h3>'.s("Vous n'avez pas enregistré de compte associé").'</h3>';
			$h .= '<p>'.$text.'</p>';
			$h .= '<a href="'.\structure\StructureUi::urlConnected('/account/').'" class="btn btn-outline-primary">'.s("Paramétrer mes numéros de compte").'</a>';
		$h .= '</div>';

		return $h;

	}

	public static function getVatRuleByAccount(Account|\company\GenericAccount $eAccount, \financialYear\FinancialYear $eFinancialYear): ?string {

		if($eAccount['class'] !== NULL) {

			// La cession d'un bien immobilisé déjà utilisé est exonérée, sauf si le bien a ouvert droit à déduction, même
			// partielle, à son achat (article 261 du CGI, 3, 1° a). À partir du 1er janvier 2027, elle ne l'est plus que pour
			// un bien utilisé exclusivement pour des opérations exonérées (CIBS, art. L213-79) ou dont la TVA d'achat a été
			// payée puis exclue en entier du droit à déduction par la loi (CIBS, art. L213-80). Seule la structure sait dans
			// quel cas est le bien : aucune règle n'est proposée, ni celle du 75 ou du 77, hors champ, ni une autre. Le 775
			// porte les cessions des exercices ouverts avant 2025.
			if(
				str_starts_with($eAccount['class'], AccountSetting::PRODUCT_ASSET_VALUE_CLASS) or
				str_starts_with($eAccount['class'], AccountSetting::PRODUCT_ASSET_VALUE_CLOSED_CLASS)
			) {
				return NULL;
			}

			foreach(AccountSetting::VAT_RULES_ACCOUNTS as $vatCode => $accounts) {

				foreach($accounts as $account) {

					if(str_starts_with($account, '!')) {
						$exclude = TRUE;
						$account = mb_substr($account, 1);
					} else {
						$exclude = FALSE;
					}

					if(AccountLabelLib::isFromClass($eAccount['class'], (string)$account)) {
						if($exclude) {
							break;
						}
						return $vatCode;
					}

				}
			}
		}

		if($eAccount['vatClass'] === NULL) {
			return \journal\Operation::VAT_HC;
		}

		return \journal\Operation::VAT_STD;

	}

	/**
	 * @param string|null $nature la catégorie d'achat qui a trouvé le compte, quand ni son numéro ni son nom ne portent le mot cherché
	 */
	public static function getAutocomplete(\structure\Structure $eStructure, Account|\company\GenericAccount $eAccount, \Search $search = new \Search(), ?string $nature = NULL): array {

		\Asset::css('media', 'media.css');

		$itemHtml = encode($eAccount['class'].' '.$eAccount['description']);
		if(
			$search->get('classPrefix')
			and $search->get('classPrefix') === (string)AccountSetting::VAT_CLASS
			and $eAccount['vatRate'] !== NULL
		) {
			$itemHtml .= ' ('.$eAccount['vatRate'].'%)';
		}
		// Un seul bloc, comme les autres listes : l'annotation se lit sous le compte et non à côté
		if($nature !== NULL) {
			$itemHtml = '<div>'.$itemHtml.'<div class="util-annotation">'.s("par la catégorie {value}", encode(\company\NatureUi::getName($nature))).'</div></div>';
		}

		$autocomplete = [
			'value' => $eAccount['class'],
			'itemHtml' => $itemHtml,
			'itemText' => $eAccount['class'].' '.$eAccount['description'],
		];

		if($search->get('withDetails')) {
			$autocomplete['class'] = encode($eAccount['class']);
			$autocomplete['description'] = encode($eAccount['description']);
			$autocomplete['structure'] = $eStructure['id'];
		}
		if($search->get('withJournal')) {
			$autocomplete['journalCode'] = ($eAccount['journalCode']['id'] ?? NULL);
		}
		if($search->get('withVat')) {

			$vatRate = 0.0;
			$vatClass = '';
			// Un compte qui ne propose aucune règle (getVatRuleByAccount()) laisse la structure choisir : ni son compte de
			// TVA rattaché ni un taux ne se proposent davantage.
			$proposesRule = (self::getVatRuleByAccount($eAccount, new \financialYear\FinancialYear()) !== NULL);

			if($proposesRule and $eAccount['vatClass'] !== NULL) {
				$vatClass = $eAccount['vatClass'];
				if($eAccount['vatRate'] !== NULL) {
					$vatRate = $eAccount['vatRate'];
				} else {
					$eAccountVat = $eAccount['vatAccount?']()->fetch();
					if($eAccountVat->notEmpty()) {
						$vatRate = $eAccountVat['vatRate'];
					} else {
						$vatRate = 0;
					}
				}
			} else if(
				$proposesRule and
				$eAccount['vatRate'] !== NULL and
				(
					str_starts_with($eAccount['class'], (string)AccountSetting::CHARGE_ACCOUNT_CLASS) or
					str_starts_with($eAccount['class'], (string)AccountSetting::PRODUCT_ACCOUNT_CLASS)
				)
			) {
				$vatRate = $eAccount['vatRate'];
			}

			$autocomplete['vatRule'] = $eAccount['vatRule'];
			// Ni une opération exonérée ni une opération hors champ ne portent de taux, même rattachées à un compte de TVA
			$autocomplete['vatRate'] = in_array($autocomplete['vatRule'], [\journal\Operation::VAT_0, \journal\Operation::VAT_HC], TRUE) ? 0 : $vatRate;
			$autocomplete['vatClass'] = $vatClass;
			// Le compte de TVA que seule la règle « Avec TVA », choisie, lirait (journal\PatternLine::acceptsVat())
			$autocomplete['vatClassStd'] = ($proposesRule or $eAccount['vatClass'] === NULL) ? '' : $eAccount['vatClass'];
		}

		return $autocomplete;

	}

	public static function getAutocompleteWithout(\structure\Structure $eStructure): array {

		$text = s("Produit sans compte");

		return [
			'value' => 0,
			'class' => '',
			'description' => $text,
			'vatRate' => 0,
			'vatClass' => '',
			'structure' => $eStructure['id'],
			'itemHtml' => $text,
			'itemText' => $text,
			'journalCode' => NULL,
		];

	}

	/**
	 * Le compte tapé, absent du plan, que l'enregistrement du formulaire crée : `created` le signale à l'écran qui l'annonce.
	 */
	public static function getAutocompleteCreatable(string $class): array {

		$item = \Asset::icon('plus-circle');
		$item .= '<div>'.s("Créer le compte {value}", encode($class)).'</div>';

		return [
			'value' => $class,
			'itemHtml' => $item,
			'itemText' => $class,
			'created' => TRUE,
		];

	}

	public static function getAutocompleteCreate(\structure\Structure $eStructure): array {

		$item = \Asset::icon('gear');
		$item .= '<div>'.s("Gérer les comptes").'</div>';

		return [
			'type' => 'link',
			'link' => \structure\StructureUi::urlConnected('/account/'),
			'itemHtml' => $item,
			'target' => '_blank',
		];

	}

	public function query(\PropertyDescriber $d, \structure\Structure $eStructure, bool $multiple = FALSE): void {

		$d->prepend = \Asset::icon('journal-text');
		$d->field = 'autocomplete';

		$d->placeholder ??= s("Commencez à saisir le numéro de compte...");
		$d->multiple = $multiple;

		$d->autocompleteUrl = \structure\StructureUi::urlConnected('/account/:query', $eStructure);

		$d->autocompleteResults = function(Account|\company\GenericAccount|string $eAccount, $e = NULL) use ($eStructure) {
			if($eStructure->empty() and $e !== NULL) {
				$eStructure = $e['structure'];
			}
			if(($eAccount['id'] ?? NULL) === 0) {
				return self::getAutocompleteWithout($eStructure);
			}

			if(is_string($eAccount)) {
				$eAccount = new \company\GenericAccount([
					'class' => $eAccount,
					'vatRate' => NULL,
					'description' => NULL,
				]);
			}

			return self::getAutocomplete($eStructure, $eAccount);
		};

	}

	public static function getAutocompleteLabel(string $query, \structure\Structure $eStructure, string $label): array {

		\Asset::css('media', 'media.css');

		return [
			'value' => $label,
			'structure' => $eStructure['id'],
			'itemHtml' => str_replace(encode($query), '<b>'.encode($query).'</b>', encode($label)),
			'itemText' => $label,
		];

	}

	public function queryLabel(\PropertyDescriber $d, \structure\Structure $eStructure, ?string $query, bool $multiple = FALSE): void {

		$d->prepend = \Asset::icon('123');
		$d->field = 'autocomplete';

		$d->placeholder ??= s("Commencez à saisir le numéro de compte...");
		$d->multiple = $multiple;

		$d->autocompleteUrl = \structure\StructureUi::urlConnected('/account/:queryLabel');
		$d->autocompleteResults = function(string $label) use ($eStructure, $query) {
			return self::getAutocompleteLabel($query, $eStructure, $label);
		};

		$d->autocompleteTextual = TRUE;
	}

	public function create(\structure\Structure $eStructure, Account $eAccount): \Panel {

		$form = new \util\FormUi();

		$h = '';

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/account/:doCreate'), ['id' => 'account-account-create', 'autocomplete' => 'off']);

		$h .= $form->asteriskInfo();

		$isAncillaryWritable = Account::isAncillaryWritable();

		$h .= $form->dynamicGroups($eAccount, ['financialYear*', 'class*', 'description*'], [
			'financialYear*' => function(\PropertyDescriber $d) use($eStructure, $eAccount, $isAncillaryWritable) {
				$values = $eStructure['cFinancialYear']->makeArray(fn($e) => ['label' => s("Exercice {value}", \financialYear\FinancialYearUi::getYear($e)), 'value' => $e['id']]);
				$d->values = $values;
				$d->required = TRUE;
				$onchange = [];
				if($eAccount['breakdownFinancialYears'] !== []) {
					$onchange[] = 'Account.checkBreakdown(this.form.qs("[data-breakdown-class]"));';
				}
				if($isAncillaryWritable) {
					$onchange[] = 'Account.checkAncillary(this.form.qs("[data-ancillary-parents]"));';
				}
				if($onchange !== []) {
					$d->attributes['onchange'] = implode(' ', $onchange);
				}
			},
			'class*' => function(\PropertyDescriber $d) use($eAccount, $isAncillaryWritable) {
				if($eAccount['breakdownFinancialYears'] !== []) {
					$d->attributes['oninput'] .= ' Account.checkBreakdown(this);';
					$d->attributes['data-breakdown-class'] = AccountSetting::PRODUCT_FINISHED_ACCOUNT_CLASS;
					$d->attributes['data-breakdown-classes'] = implode(' ', AccountSetting::PRODUCT_FINISHED_BREAKDOWN_CLASSES);
					$d->attributes['data-breakdown-financial-years'] = implode(' ', $eAccount['breakdownFinancialYears']);
					$d->after = \util\FormUi::info('<div class="color-warning">'.s("La liasse fiscale ne prévoit que les comptes de 7011 à 7014. Utilisez l'une de ces subdivisions pour vos ventes.").'</div>', 'account-breakdown-hint hide');
				} else {
					$d->after = NULL;
				}
				if($isAncillaryWritable) {
					$d->attributes['oninput'] .= ' Account.checkAncillary(this);';
					$d->attributes['onrender'] = 'Account.checkAncillary(this);';
					$d->attributes['data-ancillary-parents'] = json_encode($eAccount['ancillaryParents'], JSON_FORCE_OBJECT);
					$d->attributes['data-ancillary-parent-text'] = s("Sous-compte du {value}", '{parent}');
					$d->after .= \util\FormUi::info('', 'account-ancillary-parent hide');
				}
			},
		]);

		if($isAncillaryWritable) {
			$eFinancialYear = $eAccount['financialYear']->notEmpty() ? $eAccount['financialYear'] : $eStructure['eFinancialYear'];
			$h .= $this->getAncillaryFields($form, $eAccount, $eFinancialYear);
		}

		$h .= $form->dynamicGroups($eAccount, ['thirdParty*', 'vatClass', 'vatRate']);

		$h .= $form->group(
			content: $form->submit(s("Créer le numéro de compte"))
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-account-create',
			title: s("Ajouter un numéro de compte personnalisé"),
			body: $h
		);

	}

	public function update(\structure\Structure $eStructure, Account $eAccount): \Panel {

		$form = new \util\FormUi();

		$h = '';

		if($eAccount['incomeCategoryChanged']) {
			$h .= new AncillaryUi()->getMoveNotice($eAccount, $eAccount['movable']);
		}

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/account/:doUpdate'), ['id' => 'account-account-update', 'autocomplete' => 'off']);

		$h .= $form->asteriskInfo();
		$h .= $form->hidden('id', $eAccount['id']);

		$h .= $form->dynamicGroups($eAccount, ['financialYear*', 'class*', 'description*'], [
			'financialYear*' => function(\PropertyDescriber $d) use($eStructure) {

				$values = $eStructure['cFinancialYear']->makeArray(fn($e) => ['label' => s("Exercice {value}", \financialYear\FinancialYearUi::getYear($e)), 'value' => $e['id']]);
				$d->values = $values;
				$d->attributes = ['class' => 'disabled', 'disabled' => 'disabled'];

			},
			'class*' => function(\PropertyDescriber $d) {

				$d->attributes = ['class' => 'disabled', 'disabled' => 'disabled'];

			},
			'description*' => function(\PropertyDescriber $d) use($eAccount) {

				if($eAccount->acceptUpdateDescription() === FALSE) {
					$d->attributes = ['class' => 'disabled', 'disabled' => 'disabled'];
				}
			},
		]);

		if(Account::isAncillaryWritable() and $eAccount->isIncomeClass()) {
			$h .= $this->getAncillaryFields($form, $eAccount, $eAccount['financialYear']);
		}

		if(Account::isAncillaryWritable() and $eAccount->isSharedClass()) {
			$h .= $this->getSharedFields($form, $eAccount);
		}

		$properties = ['journalCode', 'thirdParty', 'vatClass', 'vatRate'];
		if($eAccount->acceptUpdateStatus()) {
			$properties[] = 'status';
		}

		$h .= $form->dynamicGroups($eAccount, $properties, [
			'journalCode' => function(\PropertyDescriber $d) use($eAccount) {

				if($eAccount->acceptUpdateJournalCode() === FALSE) {

					$d->attributes = ['class' => 'disabled', 'disabled' => 'disabled'];
				}
			},
			'vatClass' => function(\PropertyDescriber $d) use($eAccount) {

				if($eAccount->acceptUpdateVatClass() === FALSE) {
					$d->attributes = ['class' => 'disabled', 'disabled' => 'disabled'];
				}

			},
			'vatRate' => function(\PropertyDescriber $d) use($eAccount) {

				if($eAccount->acceptUpdateVatRate() === FALSE) {
					$d->attributes = ['class' => 'disabled', 'disabled' => 'disabled'];
				}

			},
			'thirdParty' => function(\PropertyDescriber $d) use($eAccount) {

				$d->after = \util\FormUi::info(s("Le tiers n'est pas modifié sur les écritures déjà passées sur ce numéro de compte. Modifiez-les si besoin."));

			},
			'status' => function(\PropertyDescriber $d) use($eAccount) {

				if($eAccount['status'] === Account::ACTIVE and $eAccount->acceptDisable() === FALSE) {
					$d->attributes['class'] = 'disabled';
					$d->after = \util\FormUi::info(\Asset::icon('exclamation-triangle').' '.s("Ce numéro ne peut plus être désactivé car il est déjà employé par une écriture, une trame de saisie, un produit, une vente, un client, une cagnotte, une caisse, un emprunt, une immobilisation ou un inventaire."));
				}

			},
		]);

		$submit = $form->submit(s("Modifier le numéro de compte"));

		$delete = '';
		if($eAccount->acceptDelete()) {
			$delete = $form->button(s("Supprimer ce numéro de compte"), [
				'class' => 'btn btn-outline-primary',
				'data-ajax' => \structure\StructureUi::urlConnected('/account/:doDelete', $eStructure),
				'data-confirm' => s("Confirmez-vous cette suppression définitive ?"),
				'post-id' => $eAccount['id']
			]);
		}

		$h .= $form->group(
			content: \main\DesignUi::getActionBar($submit, $delete)
		);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-account-create',
			title: s("Modifier un numéro de compte"),
			body: $h
		);

	}

	private function getAncillaryFields(\util\FormUi $form, Account $eAccount, \financialYear\FinancialYear $eFinancialYear): string {

		$main = self::getMainActivity($eFinancialYear);

		$reason = NULL;
		$action = NULL;

		if($eAccount->exists()) {

			if($eAccount['custom'] === FALSE) {
				// Un compte de la liste peut porter une part, que le panneau demande dessous : il ne reste donc pas
				// forcément dans l'activité agricole
				$reason = $eAccount->isSharedClass() ?
					s("Le {class} est un numéro proposé par Ouvretaferme. Pour activer l'activité annexe sur un compte entier, créez un sous-compte, par exemple le {class}1.", ['class' => encode($eAccount['class'])]) :
					s("Le {class} est un numéro proposé par Ouvretaferme, il reste dans l'{main}. Créez un sous-compte, par exemple le {class}1, pour votre activité annexe.", ['class' => encode($eAccount['class']), 'main' => $main]);
				$action = '<a href="'.\structure\StructureUi::urlConnected('/account/:create').'&class='.urlencode($eAccount['class']).'&financialYear='.$eFinancialYear['id'].'">'.s("Créer un sous-compte du {value}", encode($eAccount['class'])).'</a>';
			} else if($eAccount['nOperationClosed'] > 0) {
				$reason = p("{value} écriture de l'exercice {year}, qui est clos, est passée sur ce compte.", "{value} écritures de l'exercice {year}, qui est clos, sont passées sur ce compte.", $eAccount['nOperationClosed'], ['year' => \financialYear\FinancialYearUi::getYear($eAccount['eFinancialYearClosed'])]);
				$parentClass = $eAccount['eAccountParent']->notEmpty() ? $eAccount['eAccountParent']['class'] : $eAccount['class'];
				$action = '<a href="'.\structure\StructureUi::urlConnected('/account/:create').'&class='.urlencode($parentClass).'&financialYear='.$eFinancialYear['id'].'">'.s("Créer un autre sous-compte").'</a>';
			} else if($eFinancialYear->acceptAdd() === FALSE) {
				$reason = s("L'exercice {value} est clos.", \financialYear\FinancialYearUi::getYear($eFinancialYear));
			}

		}

		$isLocked = ($reason !== NULL);
		$closedValue = $eAccount->isAncillary() ? 0 : 1;

		$labels = [1 => s("oui"), 0 => s("non")];

		if($isLocked) {
			$labels[$closedValue] = \util\FormUi::radioOption($labels[$closedValue], $reason);
		}

		$field = $form->yesNo('ancillary', $eAccount->isAncillary() ? 1 : 0, [
			'yes' => $labels[1],
			'no' => $labels[0],
			'callbackRadioAttributes' => fn($option) => ($isLocked and $option['value'] === $closedValue) ? ['disabled' => 'disabled'] : [],
		]);

		if($action !== NULL) {
			$field .= \util\FormUi::getFieldAction($action);
		}

		if($eAccount->exists() and $eAccount['movable'] !== NULL and $eAccount['incomeCategoryChanged'] === FALSE) {
			$field .= \util\FormUi::getFieldAction('<a href="'.\structure\StructureUi::urlConnected('/account/ancillary:move').'&id='.$eAccount['id'].'">'.new AncillaryUi()->getMoveTitle($eAccount, $eAccount['movable']).'</a>');
		}

		$isHidden = ($eAccount->exists() === FALSE and ($eAccount['class'] === NULL or $eAccount->isIncomeClass() === FALSE));

		$h = '<div class="field-toggle-wrapper">';

			$h .= $form->group(
				s("Activité annexe").AncillaryUi::getBetaStamp().\util\FormUi::info(s("Une activité commerciale ou non commerciale exercée à côté de l'{value}, dont vous suivez les recettes sur leurs propres numéros de compte", $main)),
				$field,
				['data-wrapper' => 'ancillary', 'class' => $isHidden ? 'hide' : '']
			);

			$h .= $form->dynamicGroup($eAccount, 'incomeCategory*', function(\PropertyDescriber $d) use($isLocked, $isHidden) {

				$d->group = ['class' => 'field-toggle'.($isHidden ? ' hide' : '')];

				if($isLocked) {
					$d->attributes['callbackRadioAttributes'] = fn() => ['disabled' => 'disabled'];
				}

			});

		$h .= '</div>';

		return $h;

	}

	/**
	 * La part d'une charge partagée, sous le champ du bout 1 qui la masque quand le compte est rangé en entier
	 * (scène e2 de la planche). Sur un exercice clos, la part se lit en texte, comme toute valeur figée.
	 */
	private function getSharedFields(\util\FormUi $form, Account $eAccount): string {

		if($eAccount->acceptUpdateSharedIncomeCategory() === FALSE) {

			if($eAccount->isShared() === FALSE) {
				return '';
			}

			return $form->group(
				s("Charge partagée avec l'activité annexe").AncillaryUi::getBetaStamp(),
				'<div>'.$this->getSharedLabel($eAccount).'</div>'.\util\FormUi::info(s("L'exercice {value} est clos.", \financialYear\FinancialYearUi::getYear($eAccount['financialYear']))),
				['data-wrapper' => 'sharedIncomeCategory']
			);

		}

		$h = $form->dynamicGroup($eAccount, 'sharedIncomeCategory');
		$h .= $form->dynamicGroup($eAccount, 'sharedPartPercent*');

		return $h;

	}

	private function getShared(Account $eAccount): string {

		return '<span class="badge badge-outline">'.$this->getSharedLabel($eAccount).'</span>';

	}

	private function getSharedLabel(Account $eAccount): string {

		return s("{category} à {value} %", [
			'category' => self::getIncomeCategoriesShort()[$eAccount['sharedIncomeCategory']],
			'value' => \util\TextUi::number($eAccount['sharedPartPercent'], NULL),
		]);

	}

	/** La règle du § 440 de BOI-BA-CHAMP-10-40, sous la part d'un compte comme sous celle d'une immobilisation. */
	public static function getPartRule(): string {

		return s("Calculez-la au temps d'utilisation, ou à la surface pour un bâtiment utilisé en même temps par les deux activités. Un usage ponctuel reste agricole.");

	}

	public static function getMainActivity(\financialYear\FinancialYear $eFinancialYear): string {

		return $eFinancialYear->isAgriculturalPlan() ? s("activité agricole") : s("activité principale");

	}

	public static function getIncomeCategoriesShort(): array {

		return [
			Account::COMMERCIAL_SALES => s("Commerce"),
			Account::COMMERCIAL_FURNISHED => s("Meublé non classé"),
			Account::COMMERCIAL_FURNISHED_CLASSIFIED => s("Meublé classé, chambres d'hôtes"),
			Account::COMMERCIAL_SERVICES => s("Services"),
			Account::NON_COMMERCIAL => s("Non commerciale"),
		];

	}

	private static function getIncomeCategories(): array {

		return [
			Account::COMMERCIAL_SALES => s("Commerciale, ventes"),
			Account::COMMERCIAL_FURNISHED => s("Commerciale, meublé de tourisme non classé"),
			Account::COMMERCIAL_FURNISHED_CLASSIFIED => s("Commerciale, meublé classé, chambres d'hôtes"),
			Account::COMMERCIAL_SERVICES => s("Commerciale, services"),
			Account::NON_COMMERCIAL => s("Non commerciale"),
		];

	}

	public static function getSummaryBalanceCategories(): array {
		return [
			['min' => 10, 'max' => 12, 'name' => s("Capital, report, résultat")],
			['min' => 13, 'max' => 13, 'name' => s("Subventions d'investissement")],
			['min' => 14, 'max' => 15, 'name' => s("Provisions")],
			['min' => 16, 'max' => 16, 'name' => s("Emprunts")],
			['min' => 17, 'max' => 18, 'name' => s("Dettes rattachées, comptes de liaisons")],
			['min' => 20, 'max' => 20, 'name' => s("Immobilisations incorporelles")],
			['min' => 21, 'max' => 24, 'name' => s("Immobilisations corporelles et en cours")],
			['min' => 25, 'max' => 27, 'name' => s("Participations et autres immo. financières")],
			['min' => 28, 'max' => 28, 'name' => s("Amortissments")],
			['min' => 29, 'max' => 29, 'name' => s("Provisions pour dépréciations")],
			['min' => 30, 'max' => 30, 'name' => s("Approvisionnements et marchandises")],
			['min' => 31, 'max' => 32, 'name' => s("Animaux")],
			['min' => 33, 'max' => 34, 'name' => s("Végétaux en terre")],
			['min' => 35, 'max' => 36, 'name' => s("En cours de production")],
			['min' => 37, 'max' => 37, 'name' => s("Produits")],
			['min' => 38, 'max' => 38, 'name' => s("Inventaire permanent")],
			['min' => 40, 'max' => 40, 'name' => s("Fournisseurs")],
			['min' => 41, 'max' => 41, 'name' => s("Clients")],
			['min' => 42, 'max' => 42, 'name' => s("Personnels")],
			['min' => 43, 'max' => 43, 'name' => s("MSA et autres organismes sociaux")],
			['min' => 44, 'max' => 44, 'name' => s("État et autres collectivités publiques")],
			['min' => 45, 'max' => 45, 'name' => s("Groupe, communautés d'exploitation")],
			['min' => 46, 'max' => 46, 'name' => s("Débiteurs et créditeurs divers")],
			['min' => 47, 'max' => 47, 'name' => s("Comptes transitoires")],
			['min' => 48, 'max' => 48, 'name' => s("Comptes de régularisation")],
			['min' => 49, 'max' => 49, 'name' => s("Provisions pour dépréciation")],
			['min' => 50, 'max' => 50, 'name' => s("Valeurs mobilières de placement")],
			['min' => 51, 'max' => 51, 'name' => s("Banques")],
			['min' => 52, 'max' => 52, 'name' => s("Instruments de trésorerie")],
			['min' => 53, 'max' => 53, 'name' => s("Caisse")],
			['min' => 54, 'max' => 54, 'name' => s("Règles d'avance")],
			['min' => 58, 'max' => 58, 'name' => s("Virements internes")],
			['min' => 59, 'max' => 59, 'name' => s("Provisions pour dépréciation")],
			['min' => 603, 'max' => 603, 'name' => s("Variation des stocks")],
			['min' => 60, 'max' => 60, 'name' => s("Achats")],
			['min' => 61, 'max' => 62, 'name' => s("Charges externes")],
			['min' => 63, 'max' => 63, 'name' => s("Impôts et taxes")],
			['min' => 64, 'max' => 64, 'name' => s("Charges de personnels")],
			['min' => 65, 'max' => 65, 'name' => s("Autres charges de gestion")],
			['min' => 66, 'max' => 66, 'name' => s("Charges financières")],
			['min' => 67, 'max' => 67, 'name' => s("Charges exceptionnelles")],
			['min' => 68, 'max' => 68, 'name' => s("Dotations aux amortissements")],
			['min' => 69, 'max' => 69, 'name' => s("IS et participation des salariés")],
			['min' => 70, 'max' => 70, 'name' => s("Ventes")],
			['min' => 71, 'max' => 72, 'name' => s("Variation inventaire")],
			['min' => 73, 'max' => 73, 'name' => s("Production immobilisée")],
			['min' => 74, 'max' => 74, 'name' => s("Produits nets partiels")],
			['min' => 75, 'max' => 75, 'name' => s("Indemnités et subventions")],
			['min' => 76, 'max' => 76, 'name' => s("Produits financiers")],
			['min' => 77, 'max' => 77, 'name' => s("Produits exceptionnels")],
			['min' => 78, 'max' => 78, 'name' => s("Reprises sur amortissements")],
			['min' => 79, 'max' => 79, 'name' => s("Transferts de charges")],
		];
	}

	/**
	 * Le libellé seul d'une propriété. p() prépare aussi son champ de formulaire, jusqu'à l'URL
	 * d'autocomplétion du compte de TVA : une phrase qui nomme la propriété n'a pas à en passer par là.
	 */
	public static function getPropertyLabel(string $property): string {
		return (string)Account::model()->describer($property, self::getPropertyLabels());
	}

	private static function getPropertyLabels(): array {

		return [
			'class' => s("Numéro de compte"),
			'journalCode' => s("Code journal"),
			'description' => s("Libellé"),
			'custom' => s("Personnalisé"),
			'vatClass' => s("Compte de TVA"),
			'vatRate' => s("Taux de TVA"),
			'thirdParty' => s("Tiers"),
			'financialYear' => s("Exercice comptable"),
			'status' => s("Activé"),
			'incomeCategory' => s("Catégorie de revenu"),
			'sharedIncomeCategory' => s("Charge partagée avec l'activité annexe"),
			'sharedPartPercent' => s("Part de l'activité annexe"),
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Account::model()->describer($property, self::getPropertyLabels());

		switch($property) {

			case 'description':
				$d->quickTitle = s("Libellé du compte");
				$d->quickTitleIsLabel = TRUE;
				break;

			case 'vatClass':
				$d->autocompleteDefault = function(Account $e) use($property) {
					if($e->exists() and $e['vatClass'] !== NULL) {
						return $e['vatAccount?']()->fetch();
					}
					return NULL;
				};
				$d->wrapper = 'vatClass';
				$d->autocompleteBody = ['classPrefix' => AccountSetting::VAT_CLASS];
				new \account\AccountUi()->query($d, GET('structure', 'structure\Structure'));
				break;

			case 'journalCode':
				$d->values = fn(Account $e) => $e['cJournalCode'] ?? $e->expects(['cJournalCode']);
				// La feuille s'ouvre depuis une ligne du plan comptable, qu'elle couvre : sa tête dit de quel compte il s'agit
				$d->quickTitle = fn(Account $e) => s("{class} - {description}", ['class' => $e['class'], 'description' => $e['description']]);
				break;

			case 'vatRate':
				$d->field = 'select';
				$d->values = function(Account $e) {
					$filteredValues = array_filter(array_values(\product\ProductSetting::getVatRates($e['eStructure'])), fn($value) => $value !== NULL);
					return array_map(fn($val) => s("{value} %", $val), $filteredValues);
				};
				$d->default = function(Account $e) {

					if($e->exists() === FALSE or $e['vatRate'] === NULL) {
						return NULL;
					}

					return array_find_key((\product\ProductSetting::getVatRates($e['eStructure'])), function($vat) use($e) {
						return (float)$vat === (float)$e['vatRate'];
					});
				};
				// Comme le journal : la tête de la feuille dit de quel compte il s'agit
				$d->quickTitle = fn(Account $e) => s("{class} - {description}", ['class' => $e['class'], 'description' => $e['description']]);
				$d->after = function(\util\FormUi $form, Account $e) {

					if($e->exists() === FALSE or $e->acceptUpdateVatRate()) {
						return \util\FormUi::info((s("Taux de TVA en vigueur dans le pays configuré pour votre structure"))).'<p>'.\Asset::icon('info-circle').' '.s("Le taux choisi vaut pour les écritures à venir.").'</p>';
					}

					return NULL;

				};
				break;

			case 'class':
				$d->attributes['minlength'] = 3;
				$d->attributes['maxlength'] = 8 ;
				$d->after = fn(\util\FormUi $form, Account $e) => $e->exists() ? \util\FormUi::info(s("Vous ne pouvez pas modifier le numéro d'un compte. Pour en changer, créez un nouveau compte et utilisez-le à la place de celui-ci.")) : NULL;
				$d->attributes['oninput'] = 'Account.checkForThirdParty("'.AccountSetting::ASSOCIATE_ACCOUNT_CLASS.'");';
				break;

			case 'thirdParty':
				$d->autocompleteBody = function(\util\FormUi $form, Account $e) {
					return [
					];
				};
				new \thirdParty\ThirdPartyUi()->query($d, GET('structure', 'structure\Structure'));
				break;

			case 'incomeCategory':
				$d->field = 'radio';
				$d->values = self::getIncomeCategories();
				$d->label = fn(Account $e) => $e->isQuick() ? s("Activité annexe").AncillaryUi::getBetaStamp() : s("Catégorie de revenu");
				$d->required = fn(Account $e) => $e->isQuick() === FALSE;
				$d->placeholder = fn(Account $e) => $e->isQuick() ? s("Non, {value}", self::getMainActivity($e['financialYear'])) : NULL;
				break;

			// Les catégories proposées sont préparées par la page (`sharedCategories`), celle déjà en place comprise
			// quand plus aucun compte n'y est rangé
			case 'sharedIncomeCategory':
				$d->label .= AncillaryUi::getBetaStamp();
				$d->field = 'radio';
				$d->values = function(Account $e) {
					$values = [];
					foreach($e['sharedCategories'] as $category => $isUndeclared) {
						$values[$category] = self::getIncomeCategories()[$category].($isUndeclared ? ' <small class="color-muted">'.s("plus déclarée").'</small>' : '');
					}
					return $values;
				};
				$d->placeholder = fn(Account $e) => s("Non, {value}", self::getMainActivity($e['financialYear']));
				$d->labelAfter = \util\FormUi::info(s("Un local ou un matériel utilisé par les deux activités"));
				break;

			case 'sharedPartPercent':
				[$min, $max] = Account::model()->getPropertyRange('sharedPartPercent');
				$d->attributes += ['min' => $min, 'max' => $max, 'step' => 0.01];
				$d->unit = s("%");
				$d->after = function(\util\FormUi $form, Account $e) {

					$rule = self::getPartRule();

					if($e->isInsuranceClass()) {
						$rule .= ' '.s("Seulement pour l'assurance d'un bien utilisé par les deux activités. Une assurance de toute l'exploitation, comme la responsabilité civile, reste agricole.");
					}

					return \util\FormUi::info($rule);

				};
				break;

			case 'status':
				$d->values = [
					true => s("Oui"),
					false => s("Non"),
				];
				$d->field = 'switch';
				$d->attributes = [
					'valueOn' => Account::ACTIVE,
					'valueOff' => Account::INACTIVE,
					'labelOn' => $d->values[TRUE],
					'labelOff' => $d->values[FALSE],
				];
				break;
		}
		return $d;

	}

}

?>
