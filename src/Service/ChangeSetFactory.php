<?php

namespace ADT\DoctrineLoggable\Service;

use ADT\DoctrineLoggable\ChangeSet AS CS;
use ADT\DoctrineLoggable\Attributes AS DLA;
use ADT\DoctrineLoggable\ChangeSet\ChangeSet;
use ADT\DoctrineLoggable\ChangeSet\ToMany;
use ADT\DoctrineLoggable\Doctrine\ChangeSetType;
use ADT\DoctrineLoggable\Doctrine\EntityClass;
use ADT\DoctrineLoggable\Entity\ChangeLog;
use BackedEnum;
use DateTimeInterface;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\ManyToMany;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Proxy;
use Nette\Security\User;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Traversable;
use UnitEnum;

class ChangeSetFactory
{
	protected EntityManager $em;

	protected UnitOfWork $uow;

	private DLA\AttributeReader $reader;

	protected array $loggableEntityClasses = [];

	/**
	 * Třídy, u kterých se loguje i založení - viz LoggableEntity::$logCreate.
	 *
	 * @var array<class-string, bool>
	 */
	private array $createLoggedClasses = [];

	protected array $loggableEntityProperties = [];

	/**
	 * List of all log entries
	 *
	 * @var ChangeLog[]
	 */
	protected array $logEntries = [];

	/**
	 * Logované entity ke svým záznamům, aby je odběratel dostal spolu se záznamem
	 * a nemusel je dohledávat podle objectClass a objectId.
	 *
	 * @var array<string, object>
	 */
	private array $loggedEntities = [];

	/**
	 * Záznamy dotčené od posledního odběru, klíčované stejně jako $logEntries.
	 *
	 * @var array<string, true>
	 */
	private array $pendingLogEntries = [];

	/**
	 * Záznamy, které už odběratel jednou dostal - viz pullPendingLogEntries().
	 *
	 * @var array<string, true>
	 */
	private array $announcedLogEntries = [];

	/**
	 * Záznamy zapsané v probíhajícím flushi - po commitu se do nich doplní, co při
	 * zápisu ještě nebylo známo, viz completeLogEntries().
	 *
	 * @var array<string, true>
	 */
	private array $flushedLogEntries = [];

	/**
	 * Dostala v probíhajícím flushi některá identifikace id až po insertu?
	 */
	private bool $identificationsCompleted = false;

	protected array $scheduledEntities = [];

	/**
	 * @var ChangeSet[]
	 */
	protected array $computedEntityChangeSets = [];

	/**
	 * Entity, jejichž změnový set se právě počítá výš v rekurzi. Brání zacyklení, viz getChangeSet().
	 *
	 * @var array<string, true>
	 */
	private array $changeSetsInProgress = [];

	protected array $identifications = [];

	private User $userIdProvider;

	protected array $associationStructure = [];

	public function __construct(User $userIdProvider)
	{
		$this->reader = new DLA\AttributeReader();
		$this->userIdProvider = $userIdProvider;
	}

	// vytvori napriklad nasledujici strukturu
	//$structure = [
	//	'Entity\UserAgreement' => [
	//		[
	//			'user'
	//		]
	//	],
	//	'Entity\File' => [
	//		[
	//			'userAgreementDocument',
	//			'user'
	//		],
	//		[
	//			'branchPhoto'
	//		]
	//	]
	//];
	// jedna se o cestu od entity, na ktere se udala zmena, k materske entite, u ktere je anotace loggableEntity
	/**
	 * @throws ReflectionException
	 * @throws MappingException|\Doctrine\Persistence\Mapping\MappingException
	 */
	public function getLoggableEntityAssociationStructure($className = null, $path = []): array
	{
		if ($this->associationStructure) {
			return $this->associationStructure;
		}

		$structure = [];
		$metadataFactory = $this->em->getMetadataFactory();
		$classes = $className ? [$metadataFactory->getMetadataFor($className)] : $metadataFactory->getAllMetadata();
		foreach ($classes as $classMetadata) {
			// pokud nejsme zanoreni, tak nas zajimaji jen entity s anotaci LoggableEntity
			if (!$className && !$this->isEntityLogged($classMetadata->getName())) {
				continue;
			}

			foreach ($this->getLoggedProperties($classMetadata->getName()) as $property) {
				// zajimaji nas jen asociace, nikoliv pole
				if (!$classMetadata->hasAssociation($property->getName())) {
					continue;
				}

				$associationMapping = $classMetadata->getAssociationMapping($property->getName());
				$associationPropertyNames = [];
				if ($associationMapping['type'] === ClassMetadata::ONE_TO_ONE) {
					// na vlastnicke strane drzi zpetnou vazbu inversedBy, na inverzni mappedBy
					$associationPropertyNames = ['mappedBy', 'inversedBy'];
				}
				elseif ($associationMapping['type'] === ClassMetadata::ONE_TO_MANY){
					$associationPropertyNames = ['mappedBy'];
				}
				if ($associationPropertyNames) {
					$backReference = null;
					foreach ($associationPropertyNames as $associationPropertyName) {
						if (!empty($associationMapping[$associationPropertyName])) {
							$backReference = $associationMapping[$associationPropertyName];
							break;
						}
					}

					if ($backReference !== null) {
						$structure[$associationMapping['targetEntity']][] = array_merge([$backReference], $path);
					} else {
						$structure[$associationMapping['targetEntity']][] = $classMetadata->getName(). '::' . $property->getName();
					}
				}
			}
		}

		if ($className) {
			return $structure;
		}

		return $this->associationStructure = $structure;
	}

	/**
	 * @throws ReflectionException
	 */
	public function getLoggableEntityFromAssociationStructure($associationEntity)
	{
		$associationEntityClassName = EntityClass::of($associationEntity);
		foreach($this->associationStructure[$associationEntityClassName] as $propertyStructure) {
			if (is_array($propertyStructure)) {
				foreach ($propertyStructure as $propertyName) {
					$property = new ReflectionProperty($associationEntityClassName, $propertyName);
					$value = $property->getValue($associationEntity);

					// pokud neni nastavena hodnota, vime ze jsme ve spatne ceste
					if (!$value) {
						continue 2;
					}

					// vylezli jsme o uroven vys, je potreba nastavit aktualni tridu, ve ktere se nachazime
					$associationEntityClassName = get_class($value);
					$associationEntity = $value;
				}

				if ($value) {
					return $value;
				}
			} else {
				list ($className, $propertyName) = explode('::', $propertyStructure);
				return $this->em->getRepository($className)->findOneBy([$propertyName => $associationEntity->getId()]);
			}
		}

		return null;
	}

	/**
	 * @throws ReflectionException
	 */
	public function isEntityLogged($entityClass)
	{
		if (!array_key_exists($entityClass, $this->loggableEntityClasses)) {
			$this->loggableEntityClasses[$entityClass] = (bool) $this->findLoggableEntityAttributes($entityClass);
		}
		return $this->loggableEntityClasses[$entityClass];
	}

	/**
	 * @throws ReflectionException
	 */
	public function isCreateLogged(string $entityClass): bool
	{
		if (!array_key_exists($entityClass, $this->createLoggedClasses)) {
			$logCreate = false;
			foreach ($this->findLoggableEntityAttributes($entityClass) as $attribute) {
				$logCreate = $logCreate || $attribute->logCreate;
			}
			$this->createLoggedClasses[$entityClass] = $logCreate;
		}
		return $this->createLoggedClasses[$entityClass];
	}

	/**
	 * #[LoggableEntity] ze třídy, jejích rodičů i rozhraní.
	 *
	 * PHP atributy nedědí, ale knihovna, která entity definuje rozhraním a traitou (třída
	 * je až v projektu), jinak nemá kam napsat, že se její entity logují - třeba že se
	 * kvůli auditní stopě musí logovat i jejich založení. Atributy se neprobíjejí, sčítají:
	 * entita se loguje, když ho nese kdokoliv v hierarchii, a založení, když ho kdokoliv
	 * zapne. Jinak by obyčejné #[LoggableEntity], které projekt na třídě už má, tiše
	 * vypnulo to, co požaduje rozhraní.
	 *
	 * @return list<DLA\LoggableEntity>
	 * @throws ReflectionException
	 */
	private function findLoggableEntityAttributes(string $entityClass): array
	{
		$reflection = new ReflectionClass($entityClass);
		$classes = [...$reflection->getInterfaces()];
		for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
			$classes[] = $class;
		}

		$attributes = [];
		foreach ($classes as $class) {
			if ($attribute = $this->reader->getClassAttribute($class, DLA\LoggableEntity::class)) {
				$attributes[] = $attribute;
			}
		}
		return $attributes;
	}

	/**
	 * @throws ReflectionException
	 * @throws ORMException
	 */
	public function processLoggedEntity($entity, $relatedEntity = null): void
	{
		$entityClass = EntityClass::of($entity);

		// primarni entita bez id je vlozeni s id z databaze - loguje se, jen kdyz si o to
		// entita rekne; id se do zaznamu doplni po commitu, viz completeLogEntries()
		if (!$this->getIdentifier($entity) && !$this->isCreateLogged($entityClass)) {
			return;
		}

		$changeSet = $this->getChangeSet($entity, $relatedEntity);
		$logged = match ($changeSet->getAction()) {
			// smazani zadnou vlastnost nemeni, a presto se loguje - po nem uz data nikde nejsou
			CS\ChangeSet::ACTION_DELETE => true,
			CS\ChangeSet::ACTION_CREATE => $changeSet->isChanged() || $this->isCreateLogged($entityClass),
			default => $changeSet->isChanged(),
		};
		if (!$logged) {
			return;
		}
		$this->updateLogEntry($entity, $changeSet);
	}

	/**
	 * Zahodi cache klicovane pres spl_object_hash.
	 *
	 * Po clear() jsou vsechny entity odpojene a uvolnene, jenze PHP hash uvolneneho objektu
	 * znovu pouzije pro nekterou z tech, ktere vzniknou po nem. Nova entita by pak dostala
	 * cizi identifikaci, cizi change set a hlavne cizi, uz odpojeny ChangeLog - a flush by
	 * spadl na "entity is not managed". V dlouho bezicim procesu, ktery flushuje a clearuje
	 * v cyklu, je to jinak jen otazka casu.
	 *
	 * Cache trid a struktury asociaci se nechavaji, ty jsou klicovane nazvem tridy.
	 */
	public function onClear(): void
	{
		$this->logEntries = [];
		$this->loggedEntities = [];
		$this->pendingLogEntries = [];
		$this->announcedLogEntries = [];
		$this->flushedLogEntries = [];
		$this->identificationsCompleted = false;
		$this->identifications = [];
		$this->computedEntityChangeSets = [];
		$this->changeSetsInProgress = [];
		$this->scheduledEntities = [];
	}

	/**
	 * Vydá záznamy dotčené od posledního zavolání a označí je za vydané.
	 *
	 * Volá se z postFlush, tedy až po commitu - odběratel tak dostane jen změny,
	 * které se opravdu zapsaly, a záznam už má přidělené id.
	 *
	 * Jedna entita má v rámci requestu JEDEN záznam, který se při každém dalším
	 * flushi doplňuje. Takový záznam se proto vydá znovu s příznakem $announced,
	 * a jeho změnový set je pokaždé kumulativní - obsahuje i to, co odběratel
	 * dostal minule. Kdo staví append-only stopu, klíčuje na $logEntry->getId().
	 *
	 * @return list<array{logEntry: ChangeLog, entity: object, announced: bool}>
	 */
	public function pullPendingLogEntries(): array
	{
		$pending = [];
		foreach (array_keys($this->pendingLogEntries) as $soh) {
			$pending[] = [
				'logEntry' => $this->logEntries[$soh],
				'entity' => $this->loggedEntities[$soh],
				'announced' => isset($this->announcedLogEntries[$soh]),
			];
			$this->announcedLogEntries[$soh] = true;
		}

		// vyprázdnit PŘED vrácením: odběratel může flushnout a tím spustit další
		// postFlush, který by jinak vydal tytéž záznamy ještě jednou
		$this->pendingLogEntries = [];

		return $pending;
	}

	public function updateIdentification($entity): void
	{
		$oid = spl_object_hash($entity);
		if (array_key_exists($oid, $this->identifications)) {

			$metadata = $this->em->getClassMetadata(EntityClass::of($entity));
			$id = $metadata->getIdentifierValues($entity);

			$identification = $this->identifications[$oid];
			$identification->setId(implode('-', $id));
			$this->identificationsCompleted = true;
		}
	}

	/**
	 * Doplní do záznamů zapsaných v právě dokončeném flushi, co při jejich zápisu ještě
	 * nebylo známo. Volá se z postFlush, před ohlášením záznamů.
	 *
	 * Entita s id z databáze ho dostane až insertem, a ten proběhne až po onFlush, kde se
	 * záznam počítá. Záznam o založení entity proto vzniká bez object_id a identifikace
	 * entit vložených v témže flushi bez id - postPersist je doplní jen do objektů, už
	 * zapsaného řádku se nedotkne. Řádek se proto přepíše přímo přes DBAL: flush z postFlush
	 * Doctrine nepodporuje a změnu změnového setu by beztak neviděl, je to pořád tatáž
	 * instance.
	 *
	 * Neběží v transakci flushe, ta je už potvrzená. Kdyby přepis selhal, zůstane v databázi
	 * řádek bez object_id - založení je pořád dohledatelné podle identifikace.
	 */
	public function completeLogEntries(): void
	{
		$flushed = $this->flushedLogEntries;
		$identificationsCompleted = $this->identificationsCompleted;
		$this->flushedLogEntries = [];
		$this->identificationsCompleted = false;

		if (!$flushed) {
			return;
		}

		$metadata = $this->em->getClassMetadata(ChangeLog::class);
		foreach (array_keys($flushed) as $soh) {
			$logEntry = $this->logEntries[$soh];

			// flush selhal driv, nez se radek zapsal
			if (!$metadata->getIdentifierValues($logEntry)) {
				continue;
			}

			$objectIdCompleted = false;
			if ($logEntry->getObjectId() === null && ($objectId = $this->getIdentifier($this->loggedEntities[$soh])) !== null) {
				$logEntry->setObjectId($objectId);
				$objectIdCompleted = true;
			}

			if (!$objectIdCompleted && !$identificationsCompleted) {
				continue;
			}

			$this->em->getConnection()->update(
				$metadata->getTableName(),
				[
					$metadata->getColumnName('objectId') => $logEntry->getObjectId(),
					$metadata->getColumnName('changeSet') => $logEntry->getChangeSet(),
				],
				[$metadata->getSingleIdentifierColumnName() => $logEntry->getId()],
				[$metadata->getColumnName('changeSet') => ChangeSetType::NAME],
			);

			// jinak by dalsi flush object_id povazoval za zmenu a zapsal ho znovu
			$this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($logEntry), 'objectId', $logEntry->getObjectId());
		}
	}

	/**
	 * @param object|null $entity
	 * @param object|null $relatedEntity
	 * @return ChangeSet|null
	 * @throws ReflectionException
	 */
	protected function getChangeSet(?object $entity =  null, ?object $relatedEntity = null): ?ChangeSet
	{
		if ($entity === null) {
			return null;
		}

		$sploh = spl_object_hash($entity);
		if (isset($this->computedEntityChangeSets[$sploh])) {
			$changeSet = $this->computedEntityChangeSets[$sploh];

			// entita z drivejsiho flushe se ted maze - jeji zaznam se tim meni na smazani
			if ($this->uow->isScheduledForDelete($entity)) {
				$changeSet->setAction(CS\ChangeSet::ACTION_DELETE);
			}

		} else {
			$changeSet = new CS\ChangeSet();
			$changeSet->setIdentification($this->createIdentification($entity));
			$this->computedEntityChangeSets[$sploh] = $changeSet;

			// naplanovane entity UnitOfWork klicuje pres spl_object_id, ne pres hash jako tahle trida
			if ($this->uow->isScheduledForInsert($entity)) {
				$changeSet->setAction(CS\ChangeSet::ACTION_CREATE);
			} elseif ($this->uow->isScheduledForDelete($entity)) {
				$changeSet->setAction(CS\ChangeSet::ACTION_DELETE);
			}
		}

		// Vazby mezi entitami tvoří cykly (např. Product -> Category -> Product). Cache výš vrátí
		// rozpracovaný ChangeSet, ale procházení vlastností pod ní běželo pokaždé znovu, takže se
		// rekurze nikdy neuzavřela a zanořovala se, dokud nedošla paměť. A protože došla úplně,
		// neměl si kde alokovat ani logger - proces zhasl bez jediného záznamu v logu.
		// Do entity, která je v rekurzi rozpracovaná, se proto podruhé nezanořujeme; její změnový
		// set doplní ten výše položený průchod, který ji rozpracoval.
		if (isset($this->changeSetsInProgress[$sploh])) {
			return $changeSet;
		}
		$this->changeSetsInProgress[$sploh] = true;

		try {
			$this->collectPropertyChanges($entity, $changeSet, $relatedEntity);
		} finally {
			unset($this->changeSetsInProgress[$sploh]);
		}

		return $changeSet;
	}

	/**
	 * @throws ReflectionException
	 */
	private function collectPropertyChanges(object $entity, ChangeSet $changeSet, ?object $relatedEntity): void
	{
		$uowEntiyChangeSet = $this->uow->getEntityChangeSet($entity);
		// u proxy vraci get_class tridu proxy, ta ma vlastni properties s cizimi atributy
		foreach ($this->getLoggedProperties(EntityClass::of($entity)) as $property) {
			// hodnota se nelogovat nema - zbyde jen informace, ze se vlastnost zmenila.
			// Musi to byt pred vetvenim na typ: rozhoduje jen to, jestli Doctrine zmenu
			// hlasi, a co je to za sloupec uz je jedno, protoze se stejne nezaznamena.
			if (!$this->isPropertyValueLogged($property)) {
				if (isset($uowEntiyChangeSet[$property->getName()])) {
					$changeSet->addPropertyChange(new CS\Redacted($property->name));
				}
				continue;
			}

			// property is scalar
			$columnAnnotation = $this->reader->getPropertyAttribute($property, Column::class);
			if ($columnAnnotation) {
				if (isset($uowEntiyChangeSet[$property->getName()])) {
					$propertyChangeSet = $uowEntiyChangeSet[$property->getName()];

					$nodeScalar = new CS\Scalar($property->name, $propertyChangeSet[0], $propertyChangeSet[1]);
					$changeSet->addPropertyChange($nodeScalar);
				}
				continue;
			}

			// property is toOne association
			/** @var ManyToOne $manyToOneAnnotation */
			$manyToOneAnnotation = $this->reader->getPropertyAttribute($property, ManyToOne::class);
			/** @var OneToOne $oneToOneAnnotation */
			$oneToOneAnnotation = $this->reader->getPropertyAttribute($property, OneToOne::class);
			if ($manyToOneAnnotation || $oneToOneAnnotation) {
				$nodeAssociation = $this->getAssociationChangeSet($entity, $property);
				$changeSet->addPropertyChange($nodeAssociation);
				continue;
			}

			// property is toMany collection
			/** @var ManyToOne $manyToOneAnnotation */
			$manyToManyAnnotation = $this->reader->getPropertyAttribute($property, ManyToMany::class);
			/** @var OneToOne $oneToOneAnnotation */
			$oneToManyAnnotation = $this->reader->getPropertyAttribute($property, OneToMany::class);
			if ($manyToManyAnnotation || $oneToManyAnnotation) {

				$nodeCollection = $this->getCollectionChangeSet($entity, $property, $relatedEntity);

				$changeSet->addPropertyChange($nodeCollection);
			}

		}
	}

	/**
	 * @param $entity
	 * @param ReflectionProperty $property
	 * @param null $relatedEntity
	 * @return ToMany
	 * @throws ReflectionException
	 */
	public function getCollectionChangeSet($entity, ReflectionProperty $property, $relatedEntity = null): CS\ToMany
	{
		$nodeCollection = new CS\ToMany($property->name);

		if ($entity instanceof Proxy) {
			if (!$entity->__isInitialized()) {
				$entity->__load();
			}
		}

		/** @var PersistentCollection $collection */
		$collection = $property->getValue($entity);

		if ($collection instanceof PersistentCollection) {
			$removed = $collection->getDeleteDiff();
			$added = $collection->getInsertDiff();
		} elseif ($collection instanceof Collection) {
			$removed = [];
			$added = $collection->toArray();
		} else {
			return $nodeCollection;
		}

		foreach ($removed as $_relatedEntity) {
			$nodeCollection->addRemoved($this->createIdentification($_relatedEntity));
		}

		foreach ($added as $_relatedEntity) {
			$nodeCollection->addAdded($this->createIdentification($_relatedEntity));
		}

		if ($relatedEntity && $this->isEntityInCollection($collection, $relatedEntity)) {
			$nodeCollection->addChangeSet($this->getChangeSet($relatedEntity));
		}

		return $nodeCollection;
	}

	/**
	 * Zjistí, zda kolekce obsahuje danou entitu, aniž by ji kvůli tomu musela celou načíst.
	 *
	 * Dřív se tu procházela celá kolekce foreachem jen proto, aby se v ní našla jediná položka.
	 * Doctrine kvůli tomu zhydratovala i vazby s desetitisíci řádky (typicky historie skladových
	 * pohybů jednoho produktu) a spotřeba paměti vyšplhala přes memory_limit. Protože paměť došla
	 * úplně, neměl si už kde alokovat ani logger - proces zhasl bez jediného záznamu, takže se
	 * taková chyba nedala vůbec vystopovat.
	 *
	 * Na inverzní straně vazby (mappedBy) drží odkaz protější entita, takže příslušnost ke kolekci
	 * se pozná porovnáním toho odkazu - bez jediného dotazu do databáze. U už načtené kolekce
	 * i na vlastnící straně se chováme jako dřív; tam se nic nenačítá navíc.
	 */
	private function isEntityInCollection(Collection $collection, object $relatedEntity): bool
	{
		if (!$collection instanceof PersistentCollection || $collection->isInitialized()) {
			return $collection->contains($relatedEntity);
		}

		$mapping = $collection->getMapping();

		// Změněná entita nemusí mít s touto kolekcí nic společného - logovaná entita jich má
		// obvykle víc a všem se sem předává tatáž $relatedEntity. Entita jiného typu v kolekci
		// být nemůže, takže končíme dřív, než bychom na ní hledali neexistující mappedBy pole.
		$targetEntity = $mapping->targetEntity ?? null;
		if ($targetEntity !== null && !$relatedEntity instanceof $targetEntity) {
			return false;
		}

		$mappedBy = $mapping->mappedBy ?? null;
		if ($mappedBy === null) {
			return $collection->contains($relatedEntity);
		}

		$owner = $this->em->getClassMetadata(EntityClass::of($relatedEntity))
			->getFieldValue($relatedEntity, $mappedBy);

		return $owner === $collection->getOwner();
	}

	/**
	 * @param $entity
	 * @param ReflectionProperty $property
	 * @return CS\ToOne
	 * @throws ReflectionException
	 */
	protected function getAssociationChangeSet($entity, ReflectionProperty $property): CS\ToOne
	{
		$changeSet = null;

		/** @var ManyToOne $manyToOneAnnotation */
		$manyToOneAnnotation = $this->reader->getPropertyAttribute($property, ManyToOne::class);
		/** @var OneToOne $oneToOneAnnotation */
		$oneToOneAnnotation = $this->reader->getPropertyAttribute($property, OneToOne::class);

		$relatedEntity = $this->em->getClassMetadata(EntityClass::of($entity))->getFieldValue($entity, $property->name);
		$newIdentification = $this->createIdentification($relatedEntity);
		// an entity being created had nothing before; the same identification on both sides
		// would read as "the target stayed, only its own properties changed"
		$oldIdentification = $this->uow->isScheduledForInsert($entity) ? null : $newIdentification;

		// owning side (ManyToOne is always owning side, OneToOne only if inversedBy is set (or nothing set - unidirectional)
		if ($manyToOneAnnotation || ($oneToOneAnnotation && $oneToOneAnnotation->mappedBy === NULL)) {
			$changeSet = $this->getChangeSet($relatedEntity);
			// the old target comes from the unit of work even when the new one changed itself too
			$uowEntityChangeSet = $this->uow->getEntityChangeSet($entity);
			if (isset($uowEntityChangeSet[$property->getName()])) {
				$oldIdentification = $this->createIdentification($uowEntityChangeSet[$property->getName()][0]);
			}

			// inversed side - its OneToOne with mappedBy annotation
		} else {
			// zmeny v navazane entite se logujou stejne jako u vlastnicke strany a u toMany,
			// bez toho by property s LoggableProperty na inverzni strane nelogovala vubec nic
			$changeSet = $this->getChangeSet($relatedEntity);

			$ownerProperty = $oneToOneAnnotation->mappedBy;
			$ownerClass = $this->em->getClassMetadata(EntityClass::of($entity))
				->getAssociationTargetClass($property->name);
			$identityMap = $this->uow->getIdentityMap();
			if (isset($identityMap[$ownerClass])) {
				foreach ($identityMap[$ownerClass] as $ownerEntity) {

					if (isset($this->scheduledEntities[spl_object_hash($ownerEntity)])) {

						if ($this->scheduledEntities[spl_object_hash($ownerEntity)] == CS\ChangeSet::ACTION_DELETE) {
							if ($entity === $ownerEntity->{$ownerProperty}) {
								$oldIdentification = $this->createIdentification($ownerEntity);
								break;
							}
						} else {
							$ownerEntityChangeSet = $this->uow->getEntityChangeSet($ownerEntity);
							if (isset($ownerEntityChangeSet[$ownerProperty])) {
								if ($ownerEntityChangeSet[$ownerProperty][0] == $entity) {
									$oldIdentification = $this->createIdentification($ownerEntity);
									break;
								}
							}
						}
					}
				}
			}
		}

		$toOne = new CS\ToOne($property->name, $oldIdentification, $newIdentification);
		$toOne->setChangeSet($changeSet);
		return $toOne;
	}

	/**
	 * @param object|NULL $entity
	 * @return CS\Id|NULL
	 * @throws ReflectionException
	 */
	public function createIdentification(?object $entity = NULL): ?CS\Id
	{
		if ($entity === NULL) {
			return NULL;
		}
		$entityHash = spl_object_hash($entity);
		if (!isset($this->identifications[$entityHash])) {
			$class = EntityClass::of($entity);
			$metadata = $this->em->getClassMetadata($class);
			/** @var DLA\LoggableIdentification $identificationAnnotation */
			$identificationAnnotation = $this->reader->getClassAttribute(new ReflectionClass($class), DLA\LoggableIdentification::class);
			$identificationData = [];
			if ($identificationAnnotation) {
				foreach ($identificationAnnotation->fields as $fieldName) {
					$fieldNameParts = explode('.', $fieldName);
					$values = [$entity];
					$newValues = [];
					foreach ($fieldNameParts as $fieldNamePart) {
						foreach ($values as $value) {
							// a nullable relation anywhere along the path ends it, there is nothing to read
							if (!is_object($value)) {
								continue;
							}

							if ($value instanceof Proxy) {
								if (!$value->__isInitialized()) {
									$value->__load();
								}
							}

							$getter = 'get' . ucfirst($fieldNamePart);
							if (method_exists($value, $getter)) {
								$fieldValue = $value->$getter();
							} else {
								$fieldValue = $this->em->getClassMetadata(EntityClass::of($value))
									->getFieldValue($value, $fieldNamePart);
							}
							if (is_array($fieldValue) || $fieldValue instanceof Traversable) {
								foreach ($fieldValue as $item) {
									$newValues[] = $this->convertIdentificationValue($item);
								}
							} else {
								$newValues[] = $this->convertIdentificationValue($fieldValue);
							}
						}
						$values = $newValues;
						$newValues = [];
					}
					$identificationData[$fieldName] = implode(', ', $values);
				}
			}
			$id = $metadata->getIdentifierValues($entity);
			$identification = new CS\Id(implode('-', $id), $class, $identificationData);

			$this->identifications[$entityHash] = $identification;
		}
		return $this->identifications[$entityHash];
	}

	protected function convertIdentificationValue($value)
	{
		if ($value instanceof DateTimeInterface) {
			if ($value->format('H:i:s') == '00:00:00') {
				$value = $value->format('j.n.Y');
			} else {
				$value = $value->format('j.n.Y H:i');
			}
		} elseif ($value instanceof BackedEnum) {
			$value = $value->value;
		} elseif ($value instanceof UnitEnum) {
			$value = $value->name;
		}
		return $value;
	}

	/**
	 * @param $entityClassName
	 * @return ReflectionProperty[] keyed by property name
	 * @throws ReflectionException
	 */
	protected function getLoggedProperties($entityClassName): array
	{
		if (!isset($this->loggableEntityProperties[$entityClassName])) {
			$reflection = new ReflectionClass($entityClassName);
			$list = [];
			foreach ($reflection->getProperties() as $property) {
				$an = $this->reader->getPropertyAttribute($property, DLA\LoggableProperty::class);
				if ($an !== NULL) {
					$list[$property->getName()] = $property;
				}
			}
			$this->loggableEntityProperties[$entityClassName] = $list;
		}
		return $this->loggableEntityProperties[$entityClassName];
	}

	/**
	 * Loguje se u teto vlastnosti i hodnota? Viz LoggableProperty::$withValue.
	 */
	private function isPropertyValueLogged(ReflectionProperty $property): bool
	{
		/** @var DLA\LoggableProperty|null $attribute */
		$attribute = $this->reader->getPropertyAttribute($property, DLA\LoggableProperty::class);

		return $attribute === null || $attribute->withValue;
	}

	/**
	 * @throws ReflectionException
	 */
	public function isPropertyLogged($entityClassName, $propertyName): bool
	{
		$properties = $this->getLoggedProperties($entityClassName);
		return isset($properties[$propertyName]);
	}

	/**
	 * @throws ReflectionException
	 */
	public function getPropertyAnnotation($entityClassName, $propertyName): ?ReflectionProperty
	{
		$properties = $this->getLoggedProperties($entityClassName);
		return $properties[$propertyName] ?? NULL;
	}

	/**
	 * @throws ORMException
	 */
	public function updateLogEntry($entity, ChangeSet $changeSet): void
	{
		$soh = spl_object_hash($entity);
		$logEntry = $this->logEntries[$soh] ?? null;
		if (!$logEntry) {
			$logEntry = new ChangeLog();
			$logEntry->setIdentityClass($this->userIdProvider->getId() ? EntityClass::of($this->userIdProvider->getIdentity()) : null);
			$logEntry->setIdentityId($this->userIdProvider->getId());
			$logEntry->setObjectClass($this->em->getClassMetadata(get_class($entity))->name);
			$logEntry->setObjectId($this->getIdentifier($entity));
		}
		$logEntry->setAction($changeSet->getAction());
		$logEntry->setChangeset($changeSet);
		$this->loggedEntities[$soh] = $entity;
		$this->pendingLogEntries[$soh] = true;
		$this->flushedLogEntries[$soh] = true;
		if (!isset($this->logEntries[$soh])) {
			$this->em->persist($logEntry);
			$this->em->getUnitOfWork()->computeChangeSet($this->em->getClassMetadata(get_class($logEntry)), $logEntry);
			$this->logEntries[spl_object_hash($entity)] = $logEntry;

		} else {
			// the change set is mutated in place, so it stays the very same instance and Doctrine,
			// which compares object valued fields by identity, would not see any change
			$this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($logEntry), 'changeSet', null);
			$this->em->getUnitOfWork()->recomputeSingleEntityChangeSet($this->em->getClassMetadata(get_class($logEntry)), $logEntry);
		}
	}

	/**
	 * @param $em
	 * @return $this
	 */
	public function setEntityManager($em): static
	{
		$this->em = $em;
		$this->uow = $this->em->getUnitOfWork();
		return $this;
	}

	private function getIdentifier($entity): ?int
	{
		return $entity->getId();
	}
}
