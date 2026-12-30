<?php
namespace network;

/**
 * Les fermes qu'un réseau suit, vues par son équipe : la liste de l'onglet « Fermes », la fiche d'une ferme et ses
 * formulaires. Une ferme rattachée au réseau porte le nom de sa structure et ne s'écrit pas ici.
 */
class ProducerUi {

	public function __construct() {

		\Asset::js('network', 'network.js');

	}

	public static function url(Producer $e): string {

		return '/groupe/'.$e['community']['id'].'/ferme/'.$e['id'];

	}

	public static function urlList(\structure\Structure $eStructure, string $status = Producer::ACTIVE): string {

		return '/groupe/'.$eStructure['id'].'/membres/fermes'.($status === Producer::INACTIVE ? '?status='.Producer::INACTIVE : '');

	}

	/**
	 * Le geste d'un écran vide parce qu'aucune de ses `$structures` fermes ne partage sa production : la liste des fermes
	 * du réseau, d'où chacune s'invite (`getGear()`). Vide quand le lecteur ne peut pas les inviter
	 * (`Producer::canInviteProduction()`) ou que le réseau ne demande pas ces données.
	 */
	public static function getProductionInviteButton(\structure\Structure $eStructure, int $structures, string $class = 'btn btn-primary'): string {

		if(
			$structures === 0 or
			$eStructure->isNetwork() === FALSE or
			$eStructure->canManage() === FALSE or
			$eStructure->askedCommunityAudiences('shareProduction') === []
		) {
			return '';
		}

		return '<a href="'.self::urlList($eStructure).'" class="'.$class.'">'.s("Inviter des fermes à partager leur production").'</a>';

	}

	/**
	 * Le nom d'une ferme en lien vers sa fiche, son lieu en annotation, et la marque d'une ancienne ferme.
	 */
	public static function getLink(Producer $eProducer, \structure\Structure $eStructure): string {

		$eProducer['community'] = $eStructure;

		$place = $eProducer['place'] ?? $eProducer['postcode'];

		$h = '<a href="'.self::url($eProducer).'" class="community-stack-farm-link">'.encode($eProducer['name']).'</a>';

		if($place !== NULL) {
			$h .= ' <span class="util-annotation">'.encode($place).'</span>';
		}

		if($eProducer['status'] === Producer::INACTIVE) {
			$h .= ' <span class="badge badge-neutral">'.s("parmi les anciennes").'</span>';
		}

		return $h;

	}

	public static function getCreate(\structure\Structure $eStructure): string {

		return '<a href="/network/producer:create?community='.$eStructure['id'].'" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter une ferme").'</a>';

	}

	// Il se pose sur la ligne du titre de la liste (`getList()`), forme de `PersonUi::getFilters()`.
	protected function getFilters(\structure\Structure $eStructure, array $counts, string $status): string {

		if($counts[Producer::INACTIVE] === 0) {
			return '';
		}

		$h = '';

		foreach([Producer::ACTIVE => s("Dans le réseau"), Producer::INACTIVE => s("Anciennes")] as $key => $label) {
			$h .= \main\DesignUi::getFilterOption($label, ['href' => self::urlList($eStructure, $key)], $status === $key, (string)$counts[$key]);
		}

		return \main\DesignUi::getFilterOptions($h);

	}

	/**
	 * Les fermes du réseau, par nom, chacune ouvrant sa fiche. Le titre et le filtre se posent dès qu'une ferme est ancienne,
	 * liste vide comprise : c'est le chemin vers les anciennes.
	 */
	public function getList(\structure\Structure $eStructure, \Collection $cProducer, array $counts, string $status): string {

		$h = '';

		$filters = $this->getFilters($eStructure, $counts, $status);

		if($filters !== '') {
			$h .= \main\DesignUi::getTitle('h3', match($status) {
				Producer::ACTIVE => s("Les fermes du réseau"),
				Producer::INACTIVE => s("Les anciennes fermes du réseau")
			}, $filters);
		}

		if($cProducer->empty()) {

			$h .= '<div class="util-empty">'.match($status) {
				Producer::ACTIVE => s("Le réseau ne suit encore aucune ferme."),
				Producer::INACTIVE => s("Aucune ferme n'a quitté le réseau.")
			}.'</div>';

			return $h;

		}

		// Le plan de culture et la case qui compare vont ensemble : sans demande du réseau, ou parmi les anciennes, aucune
		// ferme n'a rien à lui accorder.
		$hasProduction = (
			$status === Producer::ACTIVE and
			$eStructure->canCompare() and
			$eStructure->askedCommunityAudiences('shareProduction') !== []
		);

		$h .= '<div class="util-table util-table-even util-table-middle util-table-stack util-table-stack-compact util-list-cards community-table-farms'.($hasProduction ? ' community-table-farms-production" data-batch="#batch-farm' : '').'">';

			$h .= '<div class="util-table-head">';
				if($hasProduction) {
					$h .= '<div></div>';
				}
				$h .= '<div>'.s("Ferme").'</div>';
				$h .= '<div>'.s("Lieu").'</div>';
				$h .= '<div>'.s("Personnes").'</div>';
				if($hasProduction) {
					$h .= '<div>'.s("Plan de culture").'</div>';
				}
				$h .= '<div></div>';
			$h .= '</div>';

			foreach($cProducer as $eProducer) {
				$h .= $this->getRow($eProducer, $eStructure, $hasProduction);
			}

		$h .= '</div>';

		if($hasProduction) {
			$h .= \structure\StructureCommunityUi::getFarmsBatch($eStructure);
		}

		return $h;

	}

	/**
	 * Au téléphone, le rang entier ouvre la fiche, qui porte les gestes : ni case ni roue. La comparaison est une page de
	 * bureau.
	 */
	protected function getRow(Producer $eProducer, \structure\Structure $eStructure, bool $hasProduction): string {

		$url = self::url($eProducer);
		$place = $eProducer['place'] ?? $eProducer['postcode'];

		$persons = [];

		foreach($eProducer['cPerson'] as $ePerson) {
			$persons[] = $this->getPersonLink($ePerson, $eStructure, $eProducer);
		}

		$h = '<div class="util-table-row util-table-row-open">';

			if($hasProduction) {

				$h .= '<div class="hide-sm-down">';
					if($eProducer['linked']) {
						$h .= \structure\StructureCommunityUi::getFarmCheckbox($eProducer['structureProducer'], $eProducer['sharesProduction'] ? ['accept-cultures'] : []);
					}
				$h .= '</div>';

			}

			$h .= '<div class="util-list-subject">';
				$h .= '<a href="'.$url.'" class="util-table-row-name">'.encode($eProducer['name']).'</a> '.self::getMark($eProducer);
			$h .= '</div>';

			$h .= '<div'.($place === NULL ? ' class="hide-sm-down"' : '').'>'.($place === NULL ? \util\TextUi::none() : encode($place)).'</div>';

			$h .= ($persons === [])
				? '<div class="hide-sm-down">'.\util\TextUi::none().'</div>'
				: '<div class="community-table-farms-persons">'.implode(', ', $persons).'</div>';

			if($hasProduction) {
				$h .= '<div class="util-table-stack-action'.($eProducer['sharesProduction'] ? '' : ' hide-sm-down').'">';
					$h .= '<div>'.$this->getSharing($eProducer).'</div>';
				$h .= '</div>';
			}

			$h .= '<div class="util-table-stack-action hide-md-up"><a href="'.$url.'">'.\Asset::icon('chevron-right').'</a></div>';

			$h .= '<div class="text-end hide-sm-down">'.$this->getGear($eProducer).'</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Seule l'exception se dit : une ferme que le réseau suit sans qu'elle soit sur Ouvretaferme, et une ferme que plus
	 * personne ne partage avec lui, dont il ne lit plus rien. Une ancienne ferme porte déjà sa marque.
	 */
	protected static function getMark(Producer $eProducer): string {

		if($eProducer['structureProducer']->empty()) {
			return '<span class="badge badge-neutral">'.s("Sans compte").'</span>';
		}

		if(
			$eProducer['linked'] === FALSE and
			$eProducer['status'] === Producer::ACTIVE
		) {
			return '<span class="badge badge-neutral">'.s("Plus partagée").'</span>';
		}

		return '';

	}

	/**
	 * Le plan de culture de la ferme, à ouvrir pour qui peut le lire. Une ferme qui n'est pas rattachée n'a rien à accorder,
	 * d'où le tiret et non « Non partagé ». Une ferme qui ne le partage pas porte la date de la dernière invitation du
	 * réseau.
	 */
	protected function getSharing(Producer $eProducer): string {

		if($eProducer['linked'] === FALSE) {
			return \util\TextUi::none();
		}

		$eStructureProducer = $eProducer['structureProducer'];

		if($eProducer['sharesProduction']) {
			return $eStructureProducer->canObserveProduction()
				? '<a href="'.\structure\StructureUi::urlCultivationSeries($eStructureProducer, season: $eStructureProducer['seasonSeries']).'" class="btn btn-sm btn-production-light">'.\Asset::icon('calendar3').'<span class="hide-sm-down"> '.s("Ouvrir").'</span></a>'
				: s("Partagé");
		}

		$h = '<span class="color-muted">'.s("Non partagé").'</span>';

		if($eProducer['productionInvitedAt'] !== NULL) {
			$h .= '<div class="util-annotation">'.s("Invitée le {date}", ['date' => \util\DateUi::numeric($eProducer['productionInvitedAt'], \util\DateUi::DATE)]).'</div>';
		}

		return $h;

	}

	/**
	 * Une personne d'une ferme : un membre ouvre sa fiche de membre, les autres la fiche que le réseau tient. Une ancienne
	 * personne d'une ferme du réseau en porte la marque ; sur une ancienne ferme, la fiche le dit déjà pour toutes.
	 */
	protected function getPersonLink(Person $ePerson, \structure\Structure $eStructure, Producer $eProducer): string {

		if($ePerson['member']->notEmpty()) {
			return '<a href="/structure/member:show?id='.$ePerson['member']['id'].'" class="community-stack-farm-link">'.PersonUi::getNameEncoded($ePerson).'</a>';
		}

		$ePerson['community'] = $eStructure;

		$h = '<a href="'.PersonUi::url($ePerson).'" class="community-stack-farm-link">'.PersonUi::getNameEncoded($ePerson).'</a>';

		if(
			$eProducer['status'] === Producer::ACTIVE and
			$ePerson['status'] === Person::INACTIVE
		) {
			$h .= ' <span class="badge badge-neutral">'.s("parmi les anciens").'</span>';
		}

		return $h;

	}

	/**
	 * Corriger et retirer une ferme que le réseau tient, pour toute l'équipe ; une ancienne ferme n'a aucun geste. Qui
	 * administre le réseau retire aussi une ferme rattachée, et l'invite à partager son plan de culture quand elle ne le
	 * partage pas. Entre deux invitations, `$renderDisabled` montre le geste fermé avec sa raison ; sans lui, il ne se
	 * montre pas.
	 */
	protected function getGestures(Producer $eProducer, \Closure $render, ?\Closure $renderDisabled = NULL): array {

		$gestures = [];

		if(
			$eProducer->canInviteProduction() and
			$eProducer->isProductionInvitable()
		) {

			$label = s("Inviter à partager son plan de culture");

			if($eProducer->acceptInviteProduction()) {
				$gestures['invite'] = $render($label, 'data-ajax="/network/producer:doInviteProduction" post-id="'.$eProducer['id'].'" data-confirm="'.encode(s("Inviter {name} à partager son plan de culture avec le réseau ? Un e-mail lui sera envoyé.", ['name' => $eProducer['name']])).'"');
			} else if($renderDisabled !== NULL) {
				$gestures['invite'] = $renderDisabled($label, s("Invitée le {date}, de nouveau possible le {next}", [
					'date' => \util\DateUi::numeric($eProducer['productionInvitedAt'], \util\DateUi::DATE),
					'next' => \util\DateUi::numeric(\structure\Affiliation::getProductionInvitableAt($eProducer['productionInvitedAt']), \util\DateUi::DATE)
				]));
			}

		}

		if($eProducer->acceptUpdate()) {
			$gestures['update'] = $render(s("Modifier"), 'href="/network/producer:update?id='.$eProducer['id'].'"');
		}

		if($eProducer->acceptUpdateStatus()) {
			$gestures['retire'] = $render(s("Retirer du réseau"), 'data-ajax="/network/producer:doUpdateStatus" post-id="'.$eProducer['id'].'" post-status="'.Producer::INACTIVE.'" data-confirm="'.encode(s("Retirer {name} du réseau ? Sa fiche passera parmi les anciennes fermes.", ['name' => $eProducer['name']])).'"', danger: TRUE);
		} else if(
			$eProducer->canExclude() and
			$eProducer->acceptExclude()
		) {
			$gestures['retire'] = $render(s("Retirer du réseau"), 'data-ajax="/structure/community:doExcludeStructure" post-id="'.$eProducer['community']['id'].'" post-structure-producer="'.$eProducer['structureProducer']['id'].'" data-confirm="'.encode($this->getExcludeConfirm($eProducer)).'"', danger: TRUE);
		}

		return $gestures;

	}

	protected function getExcludeConfirm(Producer $eProducer): string {

		$confirm = s("Retirer {name} du réseau ?", ['name' => $eProducer['name']]);

		if($eProducer['sharesProduction']) {
			$confirm .= ' '.s("L'équipe n'aura plus accès à son plan de culture.");
		}

		return $confirm.' '.s("Sa fiche passera parmi les anciennes fermes, et la ferme recevra une notification.");

	}

	protected function getGear(Producer $eProducer): string {

		$gestures = $this->getGestures(
			$eProducer,
			fn(string $label, string $attributes, bool $danger = FALSE) => '<a '.$attributes.' class="dropdown-item">'.$label.'</a>',
			fn(string $label, string $reason) => '<a class="dropdown-item disabled"><div class="util-item-label">'.$label.'</div><div class="util-item-more">'.$reason.'</div></a>'
		);

		if($gestures === []) {
			return '';
		}

		// La zone de danger de `selling\CustomerUi::getUpdate()`, sous les gestes qui corrigent la fiche.
		$danger = $gestures['retire'] ?? '';
		unset($gestures['retire']);

		$items = implode('', $gestures);

		if($danger !== '') {
			$items .= ($items === '') ? '' : '<div class="dropdown-divider"></div>';
			$items .= '<div class="dropdown-subtitle">'.\Asset::icon('exclamation-circle').'  '.s("Zone de danger").'  '.\Asset::icon('exclamation-circle').'</div>';
			$items .= $danger;
		}

		return \main\DesignUi::getGear($items, encode($eProducer['name']));

	}

	/**
	 * Le plan de culture s'ouvre de la tête pour qui peut le lire. Le retrait, geste rare, va derrière les trois points.
	 */
	public function getTitle(Producer $eProducer, int $level = 1): string {

		$isStaff = $eProducer->canRead();

		$state = match($eProducer['status']) {
			Producer::ACTIVE => self::getMark($eProducer),
			Producer::INACTIVE => '<span class="badge badge-neutral">'.s("parmi les anciennes").'</span>'
		};

		$gestures = $isStaff
			? $this->getGestures($eProducer, fn(string $label, string $attributes, bool $danger = FALSE) => '<a '.$attributes.' class="'.($danger ? 'dropdown-item' : 'btn btn-outline-secondary').'">'.$label.'</a>')
			: [];

		$retire = $gestures['retire'] ?? '';
		unset($gestures['retire']);

		if(
			$eProducer['linked'] and
			$eProducer['structureProducer']->canObserveProduction()
		) {
			$eStructureProducer = $eProducer['structureProducer'];
			$gestures = ['production' => '<a href="'.\structure\StructureUi::urlCultivationSeries($eStructureProducer, season: $eStructureProducer['seasonSeries']).'" class="btn btn-production-light">'.\Asset::icon('calendar3').' '.s("Plan de culture").'</a>'] + $gestures;
		}

		return \main\DesignUi::getPageHeader(
			encode($eProducer['name']),
			state: $state,
			back: $isStaff ? self::urlList($eProducer['community'], $eProducer['status']) : \structure\StructureUi::urlCommunityFarms($eProducer['community']),
			tools: implode(' ', $gestures),
			settings: ($retire === '') ? '' : \main\DesignUi::getMoreActions($retire),
			backLabel: $isStaff ? s("Fermes") : s("Carte"),
			level: $level
		);

	}

	public function getOne(Producer $eProducer): string {

		$h = '';

		if($eProducer['status'] === Producer::INACTIVE) {
			$h .= \main\DesignUi::getCallout('info', $eProducer['structureProducer']->empty() ?
				s("{name} n'apparait plus parmi les fermes du réseau. Sa fiche est gardée, et revient si vous ajoutez de nouveau cette ferme.", ['name' => encode($eProducer['name'])]) :
				s("{name} n'apparait plus parmi les fermes du réseau. Sa fiche est gardée, et revient si la ferme est de nouveau partagée avec le réseau.", ['name' => encode($eProducer['name'])]));
		}

		if($eProducer['linked'] === FALSE) {
			return $h.\main\DesignUi::getRecord('<ul class="util-record-list">'.$this->getItems($eProducer).'</ul>', class: 'mb-2');
		}

		$content = $this->getSystem($eProducer);
		$record = \main\DesignUi::getRecord('<ul class="util-record-list">'.$this->getItems($eProducer).'</ul>');

		$h .= \main\DesignUi::getLayoutAside(
			'<div style="order: var(--util-layout-aside-rank-content)">'.$content.'</div>',
			'<div style="order: var(--util-layout-aside-rank-record)">'.$record.'</div>',
			'md'
		);

		return $h;

	}

	/**
	 * Les informations de la fiche. L'équipe du réseau seule lit les personnes, le code postal et l'auteur de la fiche.
	 */
	protected function getItems(Producer $eProducer): string {

		$isStaff = $eProducer->canRead();
		$items = '';

		if($isStaff) {

			$persons = '<div>';
				foreach($eProducer['cPerson'] as $ePerson) {
					$persons .= '<div>'.$this->getPersonLink($ePerson, $eProducer['community'], $eProducer).'</div>';
				}
			$persons .= '</div>';

			$items .= \main\DesignUi::getRecordItem(
				($eProducer['cPerson']->count() > 1) ? s("Personnes") : s("Personne"),
				$eProducer['cPerson']->empty() ? \util\TextUi::none() : $persons
			);

		}

		$created = \util\DateUi::numeric($eProducer['createdAt'], \util\DateUi::DATE);
		$postcode = \main\DesignUi::getRecordItem(s("Code postal"), $eProducer['postcode'] === NULL ? \util\TextUi::none() : encode($eProducer['postcode']));

		if($eProducer['linked']) {

			// La carte de la ferme dit déjà où elle est.
			if(
				$isStaff and
				($eProducer['eSystem']->empty() or $eProducer['eSystem']['place'] === NULL)
			) {
				$items .= $postcode;
			}

			$items .= \main\DesignUi::getRecordItem(s("Dans le réseau"), s("depuis le {value}", $created));

		} else {

			if($eProducer['createdBy']->notEmpty()) {
				$created .= '<div class="util-annotation">'.s("par {name}", ['name' => $eProducer['createdBy']->getName()]).'</div>';
			}

			$items .= $postcode;
			$items .= \main\DesignUi::getRecordItem(s("Pays"), $eProducer['country']->empty() ? \util\TextUi::none() : encode($eProducer['country']['name']));
			$items .= \main\DesignUi::getRecordItem(s("Fiche créée le"), $created);

		}

		return $items;

	}

	/**
	 * Le lieu, les chiffres et les ateliers, par le code de la fiche publique de la ferme.
	 */
	protected function getSystem(Producer $eProducer): string {

		$ui = new \structure\ProfileUi();

		$h = $ui->getScene($eProducer['eSystem'], $eProducer['cProduction']);
		$h .= $ui->getProductions($eProducer['cProduction']);

		if($h !== '') {
			return $h;
		}

		$empty = ($eProducer->canRead() and $eProducer['cPerson']->count() === 1)
			? s("{name} n'a pas encore décrit sa ferme.", ['name' => PersonUi::getNameEncoded($eProducer['cPerson']->first())])
			: s("Cette ferme n'est pas encore décrite.");

		return '<div class="util-empty mb-2">'.$empty.'</div>';

	}

	/**
	 * « Nouvelle ferme ». Une ferme du même nom et du même code postal, active ou ancienne, est nommée sous les champs
	 * sans bloquer : « Choisir » la reprend, « Créer quand même » en fait une seconde.
	 */
	public function create(Producer $eProducer): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/network/producer:doCreate', ['id' => 'network-producer-create', 'autocomplete' => 'off']);

			$h .= $form->hidden('community', $eProducer['community']);

			if($eProducer['ePerson']->notEmpty()) {
				$h .= $form->hidden('person', $eProducer['ePerson']);
			}

			$h .= $form->dynamicGroups($eProducer, ['name', 'postcode', 'country']);

			if($eProducer['eProducerDuplicate']->notEmpty()) {

				$eProducerDuplicate = $eProducer['eProducerDuplicate'];

				$h .= $form->hidden('force', 1);
				$h .= $form->group(content: '<div class="util-block-warning mt-1">'.$this->getDuplicate($eProducerDuplicate).'</div>');
				$h .= $form->group(content: \main\DesignUi::getActionBar($this->getChoose($eProducerDuplicate, $eProducer['ePerson']), $form->submit(s("Créer quand même"), ['class' => 'btn btn-outline-primary'])));

			} else {

				$h .= $form->group(
					content: $form->submit(s("Ajouter"))
				);

			}

		$h .= $form->close();

		return new \Panel(
			id: 'panel-network-producer-create',
			title: s("Nouvelle ferme"),
			body: $h
		);

	}

	protected function getDuplicate(Producer $eProducer): string {

		$farm = '<a href="'.self::url($eProducer).'">'.encode($eProducer['name']).'</a>';

		if($eProducer['postcode'] !== NULL) {
			$farm = s("{farm} ({postcode})", ['farm' => $farm, 'postcode' => encode($eProducer['postcode'])]);
		}

		if($eProducer['cPerson']->notEmpty()) {

			$persons = $eProducer['cPerson']->makeArray(fn(Person $ePerson) => PersonUi::getNameEncoded($ePerson));
			$last = array_pop($persons);

			// « la ferme d'Alexandre Exemple », « la ferme de Hugo Exemple, Jeanne Exemple et Pierre Exemple ».
			$farm = s("{farm}, la ferme {persons},", [
				'farm' => $farm,
				'persons' => \entry\IntentionUi::of(($persons === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $persons), 'last' => $last]), lower: FALSE)
			]);

		}

		return match($eProducer['status']) {
			Producer::ACTIVE => s("{farm} est déjà dans le réseau.", ['farm' => $farm]),
			Producer::INACTIVE => s("{farm} est parmi les anciennes fermes du réseau.", ['farm' => $farm])
		};

	}

	/**
	 * « Choisir » la ferme déjà dans le réseau : la lier à la personne d'où l'on vient, ou ouvrir sa fiche. Une ancienne
	 * ferme revient (`producer:doRestore`).
	 */
	protected function getChoose(Producer $eProducer, Person $ePerson): string {

		$label = s("Choisir {farm}", ['farm' => encode($eProducer['name'])]);

		if($eProducer['status'] === Producer::INACTIVE) {
			return '<a data-ajax="/network/producer:doRestore" post-id="'.$eProducer['id'].'"'.($ePerson->notEmpty() ? ' post-person="'.$ePerson['id'].'"' : '').' class="btn btn-primary">'.$label.'</a>';
		}

		if($ePerson->notEmpty()) {
			return '<a data-ajax="/network/producerPerson:doCreate" post-person="'.$ePerson['id'].'" post-producer="'.$eProducer['id'].'" class="btn btn-primary">'.$label.'</a>';
		}

		return '<a href="'.self::url($eProducer).'" class="btn btn-primary">'.$label.'</a>';

	}

	public function update(Producer $eProducer): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/network/producer:doUpdate', ['id' => 'network-producer-update', 'autocomplete' => 'off']);

			$h .= $form->hidden('id', $eProducer);

			$h .= $form->dynamicGroups($eProducer, ['name', 'postcode', 'country']);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-network-producer-update',
			title: s("Modifier une ferme"),
			body: $h
		);

	}

	/**
	 * Une ferme du réseau dans l'autocomplétion de « Ferme » : son nom, son code postal et ses personnes. Le texte repris
	 * dans le champ reste le nom nu.
	 */
	public static function getAutocomplete(Producer $eProducer): array {

		$more = [];

		if($eProducer['postcode'] !== NULL) {
			$more[] = encode($eProducer['postcode']);
		}

		if($eProducer['cPerson']->notEmpty()) {
			$more[] = implode(', ', $eProducer['cPerson']->makeArray(fn(Person $ePerson) => PersonUi::getNameEncoded($ePerson)));
		}

		$item = '<div>';
			$item .= '<div>'.encode($eProducer['name']).' '.self::getMark($eProducer).'</div>';
			if($more !== []) {
				$item .= '<div class="util-annotation">'.implode(' · ', $more).'</div>';
			}
		$item .= '</div>';

		return [
			'value' => $eProducer['id'],
			'itemHtml' => $item,
			'itemText' => $eProducer['name']
		];

	}

	/**
	 * La dernière entrée de l'autocomplétion, forme de `\work\ToolUi::getProductCreateAutocomplete()`, « Créer une
	 * ferme » tant que rien n'est tapé : depuis la création d'une personne, elle ouvre « Nouvelle ferme » sous le champ ;
	 * depuis « Ajouter une ferme », dans un panneau (`network.js`). Les deux reçoivent le nom tapé.
	 */
	public static function getCreateAutocomplete(string $query): array {

		return [
			'class' => 'autocomplete-link',
			'value' => 'new',
			'itemHtml' => \Asset::icon('plus-circle').'<div>'.(($query === '') ? s("Créer une ferme") : s("Créer « {value} »", encode($query))).'</div>',
			'itemText' => $query
		];

	}

	/**
	 * Le champ « Ferme » d'une fiche : les premières fermes actives du réseau, le nombre des autres, puis la création. L'appelant dit le réseau
	 * (`autocompleteBody`) et le nom du champ que network.js écoute (`attributes`).
	 */
	public function query(\PropertyDescriber $d): void {

		$d->prepend = \Asset::icon('house-door');
		$d->field = 'autocomplete';
		$d->placeholder = s("Une ferme du réseau, ou une nouvelle");
		$d->autocompleteUrl = '/network/producer:query';
		$d->autocompleteResults = fn(Producer $e) => self::getAutocomplete($e);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Producer::model()->describer($property, [
			'name' => s("Nom"),
			'postcode' => s("Code postal"),
			'country' => s("Pays"),
		]);

		switch($property) {

			case 'country' :
				$d->values = fn() => \user\Country::form();
				$d->attributes = fn(\util\FormUi $form, Producer $e) => [
					'group' => is_array(\user\Country::form())
				];
				break;

		}

		return $d;

	}

}
?>
