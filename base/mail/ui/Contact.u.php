<?php
namespace mail;

class ContactUi {

	public function __construct() {

		\Asset::js('mail', 'contact.js');
		\Asset::css('mail', 'contact.css');

	}

	public static function urlOptIn(\structure\Structure $eStructure): string {
		return '/optIn/'.$eStructure['id'].'/'.$eStructure->getChecksum();
	}

	public static function unsubscribe(\structure\Structure $eStructure, ?string $email = NULL): string {

		$link = \Lime::getUrl().self::urlOptIn($eStructure);

		if($email !== NULL) {
			$link .= '?'.http_build_query(ContactLib::getOptInArguments($eStructure, $email));
		}

		$h = '<p style="font-size: 90%; border-top: 1px solid #888; margin-top: 30px; padding-top: 15px">';
			// Le lien porte son adresse chiffrée, une chaîne sans espace qui ne se coupe pas : écrite en texte, elle élargissait l'e-mail sur un téléphone
			$h .= s("Vous pouvez <link>vous désinscrire de ces communications par e-mail</link>.", ['link' => '<a href="'.encode($link).'">']);
		$h .= '</p>';

		return $h;

	}

	public function createCollection(\structure\Structure $eStructure): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/mail/contact:doCreateCollection');

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eStructure['id']);

			$h .= $form->group(
				s("Adresse e-mail des contacts à ajouter").\util\FormUi::info(s("Vous pouvez ajouter une adresse e-mail par ligne. Les adresses e-mails déjà présentes dans votre liste de contacts seront ignorées.")),
				$form->textarea('emails', attributes: ['placeholder' => s("adresse1@exemple.fr\nadresse2@exemple.fr")]),
				['data-wrapper' => 'email']
			);

			$h .= $form->group(
				self::p('newsletter')->label,
				$form->switch('newsletter', FALSE)
			);

			$h .= $form->group(
				content: $form->submit(s("Ajouter les contacts"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-contact-create',
			title: s("Ajouter des contacts"),
			body: $h
		);

	}

	/**
	 * La recherche d'un écran de structure. Ses critères sont les paramètres que lit `ContactLib::getSearch()` : une boutique
	 * et un groupe de clients y voyagent par leur id. `source` n'en est pas un : elle vient d'une boutique, dont la page
	 * ouvre la liste avec ses adresses, et le premier critère choisi la quitte.
	 */
	public function getOmnibox(\structure\Structure $eStructure, \Search $search, int $nContact): string {

		return \main\OmniboxUi::getFromSearch(
			self::getSearchQuery($search),
			self::getSearchFields($search),
			\structure\StructureUi::urlCommunicationsContact($eStructure),
			placeholder: $search->get('cShop')->empty() ? s("Adresse e-mail...") : s("Adresse e-mail, boutique..."),
			count: p("{value} contact", "{value} contacts", $nContact),
			folded: FALSE,
			class: 'util-omnibox-lg'
		);

	}

	/** Les critères que `ContactLib::applySearch()` applique, et eux seuls : la boutique y prime sur le groupe. */
	public static function getSearchQuery(\Search $search): \Search {

		return new \Search([
			'email' => $search->get('email') ?: NULL,
			'newsletter' => in_array($search->get('newsletter'), ['yes', 'no']) ? $search->get('newsletter') : NULL,
			'shop' => $search->get('shop')->empty() ? NULL : $search->get('shop')['id'],
			'optIn' => ($search->get('optIn') === 'no') ? 'no' : NULL,
			'category' => $search->get('category'),
			'group' => ($search->get('group')->empty() or $search->get('shop')->notEmpty()) ? NULL : $search->get('group')['id'],
		]);

	}

	public static function getSearchFields(\Search $search): array {

		$fields = [
			['name' => 'email', 'group' => s("Adresse e-mail"), 'text' => s("Adresses contenant {value}", '{value}')],
			[
				'name' => 'newsletter',
				'group' => s("Newsletter"),
				'values' => ['yes' => s("Inscrits")],
				'tokens' => ['yes' => s("Inscrits à la newsletter")],
				'chips' => TRUE,
				'format' => fn(string $value) => ($value === 'no') ? s("Non inscrits à la newsletter") : NULL,
			],
		];

		$cShop = $search->get('cShop');

		if($cShop->notEmpty()) {

			$shops = $cShop->makeArray(function(\shop\Shop $eShop, &$key) {
				$key = $eShop['id'];
				return $eShop['name'];
			});

			$fields[] = [
				'name' => 'shop',
				'group' => s("Clients d'une boutique"),
				'values' => $shops,
				'tokens' => array_map(fn(string $name) => s("Clients de {value}", $name), $shops),
			];

		}

		// Les critères que seule l'adresse porte : la liste ne les propose pas, et leur jeton les nomme pour qu'ils se retirent.
		$fields[] = [
			'name' => 'optIn',
			'group' => s("Consentement"),
			'values' => [],
			'format' => fn(string $value) => s("Consentement refusé"),
		];

		$fields[] = [
			'name' => 'category',
			'group' => s("Clients"),
			'values' => [],
			'format' => fn(string $value) => match($value) {
				\selling\Customer::PRIVATE => s("Clients particuliers"),
				\selling\Customer::PRO => s("Clients professionnels")
			},
		];

		// Le nom du groupe demanderait une lecture de l'id reçu, qui peut être celui d'une autre structure
		$fields[] = ['name' => 'group', 'group' => s("Groupe de clients"), 'values' => []];

		return $fields;

	}

	/** La recherche d'une AMAP, repliée sous ses onglets. */
	public function getSearch(\structure\Structure $eStructure, \Search $search): string {

		$form = new \util\FormUi();

		$h = '<div id="contact-search" class="util-block-search '.($search->empty(['source', 'cShop']) ? 'hide' : '').'">';

			$h .= $form->openAjax(\structure\StructureUi::urlCommunicationsContact($eStructure), ['method' => 'get', 'class' => 'util-search']);

				if($search->get('source') === NULL) {

					$h .= $form->searchField($form->text('email', $search->get('email'), ['placeholder' => s("Adresse e-mail")]), s("Adresse e-mail"));
					$h .= $form->searchField($form->select('newsletter', [
						'' => s("Pas de filtre"),
						'yes' => s("Seulement ceux inscrits"),
					], $search->get('newsletter'), ['required' => TRUE]), s("Newsletter"));

				}

				$h .= $form->searchField($form->select('shop', $search->get('cShop'), $search->get('shop')), s("Clients d'une boutique"));

				$h .= $form->searchSubmit(\structure\StructureUi::urlCommunicationsContact($eStructure), TRUE);

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	public function query(\PropertyDescriber $d, bool $multiple = FALSE) {

		$d->prepend ??= \Asset::icon('at');
		$d->field = 'autocomplete';

		$d->placeholder ??= s("Ajoutez un contact");
		$d->multiple = $multiple;
		$d->wrapper = 'contact';

		$d->autocompleteUrl = '/mail/contact:query';
		$d->autocompleteResults = function(Contact $e) {
			return self::getAutocomplete($e);
		};

	}

	public static function getAutocomplete(Contact $eContact): array {

		\Asset::css('media', 'media.css');
		
		$html = '<div>';
			$html .= encode($eContact['email']);
			$html .= '<br class="hide-xs-down"/>';
			$html .= '<span class="hide-sm-up">  </span>';

			if($eContact['cCustomer']->notEmpty()) {

				$html .= '<small class="color-muted">';

					$position = 0;

					foreach($eContact['cCustomer'] as $eCustomer) {
						if($position++ > 0) {
							$html .= ' / ';
						}
						$html .= encode($eCustomer->getName());
					}

				$html .= '</small>';

			}

		$html .= '</div>';

		return [
			'value' => $eContact['email'],
			'itemHtml' => $html,
			'itemText' => $eContact['email']
		];

	}

	public static function getAutocompleteCreate(\structure\Structure $eStructure): array {

		$item = \Asset::icon('plus-circle');
		$item .= '<div>'.s("Ajouter un nouveau contact").'</div>';

		return [
			'type' => 'link',
			'link' => \structure\StructureUi::urlCommunicationsContact($eStructure),
			'target' => '_blank',
			'itemHtml' => $item
		];

	}

	public function getExport(\structure\Structure $eStructure, \Collection $cContact, \Search $search) {

		// Le bouton d'une AMAP dit déjà que les adresses suivent la recherche (`getExportLink()`)
		$isFiltered = ($eStructure->isAmap() === FALSE and self::getSearchQuery($search)->empty() === FALSE);

		$h = '<div class="util-block">';

			$h .= '<h3>'.($isFiltered ? s("Adresses e-mail de cette recherche") : s("Liste des e-mails")).'</h3>';

			$h .= \main\DesignUi::getCallout(
				'info',
				$eStructure->isAmap() ?
					s("Les adhérents qui refusent vos e-mails, ou pour qui vous les avez désactivés, ne sont pas dans cette liste. Un envoi non sollicité, ou un désabonnement refusé, engage votre responsabilité et vous expose à un bannissement à vie de {siteName}.") :
					s("Les clients qui refusent vos e-mails, ou pour qui vous les avez désactivés, ne sont pas dans cette liste. Un envoi non sollicité, ou un désabonnement refusé, engage votre responsabilité et vous expose à un bannissement à vie de {siteName}.")
			);

			$emails = $cContact->getColumn('email');

			if($emails) {
				$h .= '<code id="contact-emails">'.implode(', ', array_map(encode(...), $emails)).'</code>';
				$h .= \util\TextUi::copy('#contact-emails', s("Liste copiée"), s("Copier la liste dans le presse-papier"), 'btn btn-secondary mb-1 mt-1', icon: FALSE);
			} else {
				$h .= '<p class="util-empty">'.s("Aucune adresse e-mail ne correspond aux critères.").'</p>';
			}

			$h .= '<br/><br/>';

			$h .= '<h3>'.($eStructure->isAmap() ?
				s("Lien de désabonnement à donner à vos adhérents") :
				s("Lien à donner à vos clients pour se désabonner de vos communications")
			).'</h3>';
			$h .= '<code>'.\Lime::getUrl().ContactUi::urlOptIn($eStructure).'</code>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le geste qui rend les adresses de la liste, sous les mêmes critères, dans le bloc que `getList()` lui réserve. Dans une
	 * barre (`$inBar`), il en prend la forme et se raccourcit au téléphone : les jetons y montrent la recherche, et le titre
	 * de `getExport()` dit que les adresses la suivent.
	 */
	public function getExportLink(\structure\Structure $eStructure, \Search $search, bool $inBar = FALSE): string {

		if($inBar) {
			// `hide-sm-up` : le CSS ne tire pas « les e-mails » de « les adresses e-mail », et chaque phrase se traduit entière
			$label = \main\DesignUi::getActionLabel('envelope-at', '<span class="hide-xs-down">'.s("Récupérer les adresses e-mail").'</span><span class="hide-sm-up">'.s("Récupérer les e-mails").'</span>');
		} else if($search->empty(['source', 'cShop'])) {
			$label = s("Récupérer les adresses e-mail");
		} else {
			$label = s("Récupérer les adresses e-mail de cette recherche");
		}

		return '<a data-ajax="/mail/contact:export?'.http_build_query(['id' => $eStructure['id']] + $_GET).'" data-ajax-method="get" class="btn '.($inBar ? 'btn-outline-secondary' : 'btn-outline-primary').'" id="contact-export-link">'.$label.'</a>';

	}

	/** `$withExport` pose la récupération des adresses au-dessus de la liste, pour un écran dont la barre ne la porte pas. */
	public function getList(\structure\Structure $eStructure, \Collection $cContact, int $nContact, int $page, \Search $search, bool $withExport = TRUE) {

		$h = '';

		if($cContact->empty()) {

			// Au-delà de la dernière page, la structure a des contacts : le constat d'origine reste
			if($nContact > 0) {
				$h .= '<div class="util-empty">'.s("Il n'y a aucun contact à afficher.").'</div>';
				return $h;
			}

			// Sous une recherche, la structure a des contacts : le bloc ne l'invite pas à en ajouter
			if($search->empty(['source', 'cShop']) === FALSE) {
				return \main\DesignUi::getBlockEmpty(s("Aucun contact ne correspond à cette recherche"));
			}

			// Le geste suit le droit du bouton de tête, que la vue retire alors (HeaderUi::getMailing())
			if(new Contact(['structure' => $eStructure])->canCreate() === FALSE) {
				return \main\DesignUi::getBlockEmpty(s("Aucun contact"));
			}

			return \main\DesignUi::getBlockEmpty(
				s("Aucun contact"),
				s("Ajoutez les personnes à qui vous écrivez."),
				'<a href="/mail/contact:createCollection?structure='.$eStructure['id'].'" class="btn btn-primary">'.s("Nouveaux contacts").'</a>'
			);

		}

		if($cContact->count() > 0) {

			if($withExport) {
				$h .= '<div class="mb-1">'.$this->getExportLink($eStructure, $search).'</div>';
			}

			$h .= '<div id="contact-export" '.($search->get('source') === 'shop' ? 'onrender="Contact.loadExport()"' : '').'></div>';

		}

		$h .= '<div class="stick-md">';

			$h .= '<table class="contact-item-table util-table-stack util-list-cards">';

				$h .= '<thead class="thead-sticky">';

					$h .= '<tr>';
						$h .= '<th rowspan="2">'.$search->linkSort('email', s("Adresse e-mail")).'</th>';
						$h .= '<th rowspan="2" class="text-center hide-sm-down">'.$search->linkSort('createdAt', s("Depuis"), SORT_DESC).'</th>';
						$h .= '<th rowspan="2" class="text-center">'.s("Consentement<br/>pour recevoir<br/>des e-mails").'</th>';
						$h .= '<th rowspan="2" class="text-center">'.s("Envoyer<br/>des e-mails").'</th>';
						$h .= '<th rowspan="2" class="text-center">'.s("Newsletter").'</th>';
						$h .= '<th rowspan="2" class="hide-xl-down">'.$search->linkSort('lastSent', s("Dernier<br/>e-mail<br/>envoyé"), SORT_DESC).'</th>';
						$h .= '<th colspan="4" class="text-center hide-md-down">'.s("Statistiques depuis le 14 juin 2025 *").'</th>';
						$h .= '<th rowspan="2"></th>';
					$h .= '</tr>';

					$h .= '<tr>';
						$h .= '<th class="text-center hide-md-down">'.$search->linkSort('sent', s("Envoyés"), SORT_DESC).'</th>';
						$h .= '<th class="text-center hide-md-down">'.$search->linkSort('delivered', s("Reçus"), SORT_DESC).'</th>';
						$h .= '<th class="text-center hide-md-down">'.$search->linkSort('opened', s("Lus"), SORT_DESC).'</th>';
						$h .= '<th class="text-center hide-md-down">'.$search->linkSort('blocked', s("Bloqués"), SORT_DESC).'</th>';
					$h .= '</tr>';

				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cContact as $eContact) {

					$h .= '<tr id="contact-'.$eContact['id'].'" class="util-table-row-open">';

						$h .= '<td class="util-list-subject">';
							$h .= '<div class="contact-item-email">'.encode($eContact['email']).'</div>';

							if($eContact['cCustomer']->notEmpty()) {
								$h .= '<div class="util-annotation util-table-stack-table-only">'.$this->getCustomers($eStructure, $eContact).'</div>';
							}

							if($eContact['spam'] > 0) {
								$h .= '<div class="util-annotation util-table-stack-table-only">'.$this->getSpam($eContact).'</div>';
							}

						$h .= '</td>';

						$h .= '<td class="text-center hide-sm-down">';
							$h .= \util\DateUi::numeric($eContact['createdAt'], \util\DateUi::DATE);
						$h .= '</td>';

						$h .= '<td class="text-center util-table-stack-table-only">';
							if($eContact['optIn'] === NULL) {
								$h .= \Asset::icon('question-circle');
							} else if($eContact['optIn'] === TRUE) {
								$h .= '<div class="color-success">'.\Asset::icon('check-circle').' '.s("Acceptation").'</div>';
							} else if($eContact['optIn'] === FALSE) {
								$h .= '<div class="color-danger">'.\Asset::icon('x-circle').' '.s("Refus").'</div>';
							}
						$h .= '</td>';

						if(self::hasSwitches($eContact) === FALSE) {
							$h .= '<td class="text-center t-highlight util-table-stack-table-only" colspan="2">';
								$h .= '<div class="color-muted">'.s("Impossible").' <small>'.$this->getImpossible($eStructure, $eContact).'</small></div>';
							$h .= '</td>';
						} else {

							$h .= '<td class="text-center t-highlight util-table-stack-table-only">';
								$h .= $this->toggleActive($eContact);
							$h .= '</td>';
							$h .= '<td class="text-center t-highlight util-table-stack-table-only">';
								$h .= $this->toggleNewsletter($eContact);
							$h .= '</td>';

						}

						$h .= '<td class="hide-xl-down">';

							if($eContact['lastSent'] !== NULL) {
								$h .= \util\DateUi::secondToDuration(\Clock::timestamp() - strtotime($eContact['lastSent']), \util\DateUi::AGO, maxNumber: 1);
							} else {
								$h .= '/';
							}

						$h .= '</td>';

						$h .= $this->getStats($eContact);

						// Second rendu, pour la carte seule : ce que le tableau dit en colonnes y tient en un état et une phrase, et le CSS
						// ne tire pas « Campagnes coupées » d'un interrupteur ni « 3 bloqués » d'une colonne de nombres. La cellule de la
						// corbeille reste la dernière, qui porte au bureau le retrait du bord.
						$h .= '<td id="contact-state-'.$eContact['id'].'" class="util-table-stack-action util-table-stack-action-text util-table-stack-card-only">'.self::getState($eStructure, $eContact).'</td>';
						$h .= '<td id="contact-details-'.$eContact['id'].'" class="util-table-stack-parts util-table-stack-muted util-table-stack-card-only">'.$this->getDetails($eContact).'</td>';

						$h .= \main\DesignUi::getListSwipe($this->getSwipe($eContact));

						$h .= '<td class="td-min-content util-table-stack-action">';
							$h .= '<div class="util-table-stack-table-only"><a data-ajax="/mail/contact:doDelete" post-id="'.$eContact['id'].'" data-confirm="'.$this->getDeleteConfirm().'" class="btn btn-only-icon btn-outline-primary">'.\Asset::icon('trash').'</a></div>';
							$h .= '<a href="/mail/contact:get?id='.$eContact['id'].'" class="util-table-stack-card-only">'.\Asset::icon('chevron-right').'</a>';
						$h .= '</td>';

					$h .= '</tr>';

				}

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		if($nContact !== NULL and $page !== NULL) {
			$h .= \util\TextUi::pagination($page, $nContact / 100);
		}

		$h .= \main\DesignUi::getCallout('info', s("* Les statistiques d'e-mails reçus, lus et bloqués sont des estimations qui ne sont pas fiables à 100 %."), 'hide-sm-down');

		return $h;

	}

	/** La fiche d'un contact, que son rang ouvre au téléphone : ce que le tableau dit de lui, et les gestes de son rang. */
	public function getPanel(\structure\Structure $eStructure, Contact $eContact): \Panel {

		$items = '';

		if($eContact['cCustomer']->notEmpty()) {

			$items .= \main\DesignUi::getRecordItem(
				$eStructure->isAmap() ?
					p("Adhérent", "Adhérents", $eContact['cCustomer']->count()) :
					p("Client", "Clients", $eContact['cCustomer']->count()),
				$this->getCustomers($eStructure, $eContact)
			);

		}

		$items .= \main\DesignUi::getRecordItem(s("Consentement"), match($eContact['optIn']) {
			NULL => s("Pas de consentement explicite"),
			TRUE => '<span class="color-success">'.\Asset::icon('check-circle').' '.s("Acceptation").'</span>',
			FALSE => '<span class="color-danger">'.\Asset::icon('x-circle').' '.s("Refus").'</span>'
		});

		if(self::hasSwitches($eContact)) {
			$items .= \main\DesignUi::getRecordItem(s("Envoyer les campagnes"), $this->toggleActive($eContact));
			$items .= \main\DesignUi::getRecordItem(s("Newsletter"), $this->toggleNewsletter($eContact));
		} else {
			$items .= \main\DesignUi::getRecordItem(s("Envoyer les campagnes"), s("Impossible").' <span class="util-annotation">'.$this->getImpossible($eStructure, $eContact).'</span>');
		}

		$items .= \main\DesignUi::getRecordItem(s("Depuis le"), \util\DateUi::numeric($eContact['createdAt'], \util\DateUi::DATE));

		if($eContact['lastSent'] !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("Dernier e-mail"), \util\DateUi::ago($eContact['lastSent']));
		}

		$h = \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', layout: 'plain', fit: 'wide', class: 'mb-2');

		if($eContact['sent'] > 0) {

			$h .= \main\DesignUi::getFigures([
				$this->getFigure($eContact['sent'], s("Envoyés")),
				$this->getFigure($eContact['delivered'], s("Reçus"), $eContact['sent']),
				$this->getFigure($eContact['opened'], s("Lus"), $eContact['delivered']),
				$this->getFigure($eContact['failed'], s("Bloqués"), $eContact['sent'])
			], class: 'mb-1');

			if($eContact['spam'] > 0) {
				$h .= '<p class="util-annotation">'.$this->getSpam($eContact).'</p>';
			}

			$h .= '<p class="util-annotation mb-2">'.s("Les statistiques d'e-mails reçus, lus et bloqués sont des estimations qui ne sont pas fiables à 100 %.").'</p>';

		}

		$h .= '<a data-ajax="/mail/contact:doDelete" post-id="'.$eContact['id'].'" data-confirm="'.$this->getDeleteConfirm().'" class="btn btn-outline-danger">'.s("Supprimer le contact").'</a>';

		return new \Panel(
			id: 'panel-contact',
			title: encode($eContact['email']),
			body: $h
		);

	}

	/** Un nombre d'e-mails de la fiche, et sa part de `$total`. */
	protected function getFigure(int $value, string $label, int $total = 0): string {

		return \main\DesignUi::getFigure(
			\util\TextUi::number($value),
			$label,
			annotation: ($total > 0) ? \util\TextUi::pc($value / $total * 100) : '',
			labelTop: TRUE
		);

	}

	/** Les clients d'un contact, chacun menant à sa page. Une AMAP n'ouvre pas celle d'un client, mais celle d'un adhérent. */
	protected function getCustomers(\structure\Structure $eStructure, Contact $eContact): string {

		return implode(' / ', $eContact['cCustomer']->makeArray(
			fn(\selling\Customer $eCustomer) => '<a href="'.($eStructure->isAmap() ? \amap\CustomerUi::url($eCustomer) : \selling\CustomerUi::url($eCustomer)).'">'.encode($eCustomer->getName()).'</a>'
		));

	}

	/** Les e-mails qu'un contact a signalés, dits en plus court (`$short`) sur la carte du téléphone, à côté du nombre d'e-mails. */
	protected function getSpam(Contact $eContact, bool $short = FALSE): string {

		return \Asset::icon('flag').' '.($short ?
			p("{value} signalé indésirable", "{value} signalés indésirables", $eContact['spam'], ['value' => \util\TextUi::number($eContact['spam'])]) :
			p("{value} e-mail signalé comme indésirable", "{value} e-mails signalés comme indésirables", $eContact['spam']));

	}

	/** Pourquoi un contact n'a pas d'interrupteur (`hasSwitches()`). */
	protected function getImpossible(\structure\Structure $eStructure, Contact $eContact): string {

		if($eContact['optIn'] === FALSE) {
			return $eStructure->isAmap() ? s("(refus de l'adhérent)") : s("(refus du client)");
		}

		return $eStructure->isAmap() ? s("(ancien adhérent)") : s("(client désactivé)");

	}

	protected function getDeleteConfirm(): string {
		return encode(s("Vous allez supprimer un contact. Même supprimé, il est recréé automatiquement dès qu'un e-mail lié à ses commandes doit lui être envoyé. Continuer ?"));
	}

	/** Pourquoi un contact ne reçoit pas les campagnes, au bout de son rang au téléphone. Vide quand il les reçoit. */
	public static function getState(\structure\Structure $eStructure, Contact $eContact): string {

		if($eContact['optIn'] === FALSE) {
			return '<span class="color-danger-on-light">'.s("Refus").'</span>';
		}

		if($eContact['activeCustomer'] === FALSE) {
			return $eStructure->isAmap() ? s("Ancien adhérent") : s("Client désactivé");
		}

		return $eContact['active'] ? '' : s("Campagnes coupées");

	}

	/** Ce que la carte du téléphone dit d'un contact sous son adresse, un élément par valeur, un zéro n'y figurant pas. */
	public function getDetails(Contact $eContact): string {

		$h = '';

		if($eContact['cCustomer']->notEmpty()) {
			$h .= '<span>'.implode(' / ', $eContact['cCustomer']->makeArray(fn(\selling\Customer $eCustomer) => encode($eCustomer->getName()))).'</span>';
		}

		if($eContact['spam'] > 0) {
			$h .= '<span class="util-unit color-danger-on-light">'.$this->getSpam($eContact, short: TRUE).'</span>';
		}

		if($eContact['sent'] > 0) {
			$h .= '<span class="util-unit">'.p("{value} e-mail", "{value} e-mails", $eContact['sent'], ['value' => \util\TextUi::number($eContact['sent'])]).'</span>';
		}

		if($eContact['failed'] > 0) {
			$h .= '<span class="util-unit color-danger-on-light">'.p("{value} bloqué", "{value} bloqués", $eContact['failed'], ['value' => \util\TextUi::number($eContact['failed'])]).'</span>';
		}

		if($eContact['newsletter'] and self::hasSwitches($eContact)) {
			$h .= '<span>'.s("Newsletter").'</span>';
		}

		return $h;

	}

	/**
	 * Le geste que le glissé découvre sous la carte, au téléphone : celui de l'interrupteur « Envoyer les campagnes »,
	 * que le tableau ne montre pas non plus à un contact qui refuse ou dont les fiches client sont désactivées.
	 */
	public function getSwipe(Contact $eContact): string {

		if(
			$eContact->canWrite() === FALSE or
			self::hasSwitches($eContact) === FALSE
		) {
			return '';
		}

		$attributes = attrs($this->getActiveAttributes($eContact));

		return $eContact['active'] ?
			\main\DesignUi::getListSwipeAction('bell-slash', s("Couper les campagnes"), 'primary', $attributes) :
			\main\DesignUi::getListSwipeAction('bell', s("Rétablir les campagnes"), 'success', $attributes);

	}

	protected static function hasSwitches(Contact $eContact): bool {
		return ($eContact['optIn'] !== FALSE and $eContact['activeCustomer'] !== FALSE);
	}

	public function getStats(Contact $eContact): string {

		$h = '<td class="contact-item-stat t-highlight hide-md-down">';
			$h .= '<span style="font-size: 1.25rem">'.$eContact['sent'].'</span>';
		$h .= '</td>';

		$h .= '<td class="contact-item-stat t-highlight hide-md-down">';
			if($eContact['sent'] > 0) {
				$h .= '<span>'.$eContact['delivered'].'</span>';
				$h .= '<div class="contact-item-stat-percent">'.\util\TextUi::pc($eContact['delivered'] / $eContact['sent'] * 100).'</div>';
			}
		$h .= '</td>';

		$h .= '<td class="contact-item-stat t-highlight hide-md-down">';
			if($eContact['delivered'] > 0) {
				$h .= '<span>'.$eContact['opened'].'</span>';
				$h .= '<div class="contact-item-stat-percent">'.\util\TextUi::pc($eContact['opened'] / $eContact['delivered'] * 100).'</div>';
			}
		$h .= '</td>';

		$h .= '<td class="contact-item-stat t-highlight hide-md-down">';
			if($eContact['sent'] > 0) {
				$blocked = $eContact['failed'];
				$h .= '<span '.($blocked > 0 ? 'class="color-danger"' : '').'>'.$blocked.'</span>';
				$h .= '<div class="contact-item-stat-percent">'.\util\TextUi::pc($blocked / $eContact['sent'] * 100).'</div>';
			}
		$h .= '</td>';

		return $h;
		
	}

	public function toggleActive(Contact $eContact) {

		return \util\TextUi::switch([
			'data-reference' => 'contact-active-switch-'.$eContact['id'],
			'disabled' => $eContact->canWrite() === FALSE
		] + $this->getActiveAttributes($eContact), $eContact['active']);

	}

	protected function getActiveAttributes(Contact $eContact): array {

		return [
			'data-ajax' => $eContact->canWrite() ? '/mail/contact:doUpdateActive' : NULL,
			'post-id' => $eContact['id'],
			'post-active' => $eContact['active'] ? FALSE : TRUE
		];

	}

	public function toggleNewsletter(Contact $eContact) {

		return \util\TextUi::switch([
			'data-reference' => 'contact-newsletter-switch-'.$eContact['id'],
			'disabled' => $eContact->canWrite() === FALSE,
			'data-ajax' => $eContact->canWrite() ? '/mail/contact:doUpdateNewsletter' : NULL,
			'post-id' => $eContact['id'],
			'post-newsletter' => $eContact['newsletter'] ? FALSE : TRUE
		], $eContact['newsletter']);

	}

	public function getOpt(Contact $eContact): string {

		$h = '<h3>'.s("Préférences de communication par e-mail").'</h3>';
		$h .= \main\DesignUi::getCallout('info', s("Les préférences d'envoi des e-mails ne s'appliquent qu'aux campagnes de communications que vous faites auprès de {value}. Les e-mails directement liés aux commandes et à la facturation sont toujours envoyés.", ['value' => '<u>'.encode($eContact['email']).'</u>']));

		// Une rangée par préférence, le libellé au-dessus de sa valeur au téléphone.
		$send = ($eContact->getOptIn() === FALSE) ? s("Impossible") : $this->toggleActive($eContact);

		$optIn = match($eContact->getOptIn()) {
			NULL => \Asset::icon('question-circle').' '.s("Pas de consentement explicite"),
			TRUE => '<span class="color-success">'.\Asset::icon('check-circle-fill', ['class' => 'asset-icon-lg']).' '.s("Acceptation explicite de vos communications").'</span>',
			FALSE => '<span class="color-danger">'.\Asset::icon('x-circle-fill', ['class' => 'asset-icon-lg']).' '.s("Refus explicite de vos communications").'</span>'
		};

		$items = \main\DesignUi::getRecordItem(s("Envoyer les campagnes"), $send, class: 'util-record-item-wide');
		$items .= \main\DesignUi::getRecordItem(s("Consentement donné par le client pour recevoir vos communications par e-mail"), $optIn, class: 'util-record-item-wide');

		$h .= \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', class: 'mb-3');

		if($eContact->getOptIn() === FALSE) {
			$h .= '<div class="util-block-danger mb-2">'.s("Ce client a refusé explicitement de recevoir des e-mails de communication de votre part. Outrepasser ce refus de consentement conduira à l'exclusion de votre structure de la plateforme {siteName}.").'</div>';
		}

		return $h;

	}

	public function updateOptIn(\Collection $cContact): \Panel {

		$form = new \util\FormUi();

		$h = '';

		$h .= $form->openAjax('/mail/contact:doUpdateOptIn');

			$h .= '<h3>'.s("Recevoir les communications des producteurs").'</h3>';

			$h .= \main\DesignUi::getCallout('info', s("Vos producteurs sont susceptibles de vous envoyer des communications par e-mail, selon une fréquence et un contenu qu'ils choisissent eux-mêmes. Vous pouvez choisir de recevoir ces communications ou les refuser."));

			foreach($cContact as $eContact) {

				$h .= $form->group(
					\structure\StructureUi::link($eContact['structure'], TRUE),
					$form->yesNo('structures['.$eContact['structure']['id'].']', $eContact['optIn'] ?? TRUE, [
						'yes' => s("Oui, les recevoir"),
						'no' => s("Ne rien recevoir")
					])
				);

			}

			$h .= $form->group(
				content: $form->submit(s("Enregistrer mes préférences"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-contact-email',
			title: s("Préférences de communication par e-mail"),
			body: $h
		);

	}

	public static function getNewsletterEmail(Contact $eContact): array {

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Une personne intéressée par votre lettre d'information vient de s'inscrire depuis votre site internet.").'</p>';

		return \main\MailSoftwareUi::format(
			s("Nouvelle inscription à votre lettre d'information"),
			$content,
			facts: [s("Adresse e-mail") => encode($eContact['email'])],
			footer: FALSE
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Contact::model()->describer($property, [
			'email' => s("Adresse e-mail"),
			'newsletter' => s("Inscrire à votre newsletter"),
		]);

		switch($property) {


		}

		return $d;

	}

}
?>
