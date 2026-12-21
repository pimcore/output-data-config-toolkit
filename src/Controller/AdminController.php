<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace OutputDataConfigToolkitBundle\Controller;

use OutputDataConfigToolkitBundle\Event\InitializeEvent;
use OutputDataConfigToolkitBundle\Event\OutputDataConfigToolkitEvents;
use OutputDataConfigToolkitBundle\Event\SaveConfigEvent;
use OutputDataConfigToolkitBundle\OutputDefinition;
use OutputDataConfigToolkitBundle\Service;
use Pimcore\Controller\Traits\JsonHelperTrait;
use Pimcore\Controller\UserAwareController;
use Pimcore\Helper\ParameterBagHelper;
use Pimcore\Logger;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Objectbrick\Definition;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Class AdminController
 */
#[Route('/admin')]
class AdminController extends UserAwareController
{
    use JsonHelperTrait;

    private const BUNDLE_PERMISSION = 'bundle_outputDataConfigToolkit';

    private const NOT_FOUND_SUFFIX = ' not found.';

    public function __construct(protected TranslatorInterface $translator)
    {
    }

    // @var string[] $defaultGridClasses
    private $defaultGridClasses = [];

    // @var bool $orderByName
    private $orderByName = false;

    /**
     * @return string[]
     */
    public static function getSubscribedServices(): array
    {
        $services = parent::getSubscribedServices();
        $services['translator'] = TranslatorInterface::class;

        return $services;
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/initialize')]
    public function initializeAction(Request $request, EventDispatcherInterface $eventDispatcher)
    {
        $this->checkBundlePermission();

        $objectId = ParameterBagHelper::getInt($request->query, 'id');
        $object = AbstractObject::getById($objectId);

        if (!$object) {
            return $this->jsonResponse(['error' => true, 'object' => (object)[]]);
        }

        if (!$object->isAllowed('view', $this->getPimcoreUser())) {
            return $this->jsonResponse(['success' => false, 'object' => false]);
        }

        $event = new InitializeEvent($object);
        $eventDispatcher->dispatch($event, OutputDataConfigToolkitEvents::INITIALIZE);

        if ($event->getHideConfigTab()) {
            // do not show output config tab
            return $this->jsonResponse(['success' => true, 'object' => false]);
        }

        $resultObject = $event->getObject();
        if ($resultObject->getId() !== $object->getId() && !$resultObject->isAllowed('view', $this->getPimcoreUser())) {
            return $this->jsonResponse(['success' => false, 'object' => false]);
        }

        $data = ['id' => $resultObject->getId()];

        return $this->jsonResponse(['success' => true, 'object' => $data]);
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/get-output-configs')]
    public function getOutputConfigsAction(Request $request)
    {
        $this->checkBundlePermission();

        // check the object first: initializing the channels writes missing root configurations
        $objectId = ParameterBagHelper::getInt($request->request, 'object_id');
        $object = $this->getObjectIfAllowed($objectId, 'view');

        Service::initChannelsForRootobject();
        $channels = Service::getChannels();

        $classList = $this->getFilteredClassDefinitionList($request);

        if ($this->getOrderByName()) {
            $classList->setOrderKey('name');
            $classList->setOrder('ASC');
        }

        $classList = $classList->load();

        $outputDefinitions = [];
        foreach ($classList as $class) {
            foreach ($channels as $channel) {
                $def = $this->getOutputDefinitionForObjectAndChannel($object, $class->getId(), $channel);
                if ($def === null) {
                    continue;
                }
                $outputDefinitions[] = [
                    'id' => $def->getId(),
                    'classname' => $this->translator->trans($class->getName(), [], 'admin'),
                    'channel' => $this->translator->trans($channel, [], 'admin'),
                    'object_id' => $def->getObjectId(),
                    'is_inherited' => $def->getObjectId() != $objectId
                ];
            }
        }

        return $this->jsonResponse(['success' => true, 'data' => $outputDefinitions]);
    }

    /**
     * @param $object
     * @param $classId
     * @param $channel
     *
     * @return OutputDefinition|null
     */
    private function getOutputDefinitionForObjectAndChannel($object, $classId, $channel)
    {
        $outputDefinition = OutputDefinition::getByObjectIdClassIdChannel($object->getId(), $classId, $channel);
        if (empty($outputDefinition)) {
            $parent = $object->getParent();
            if (!empty($parent)) {
                return $this->getOutputDefinitionForObjectAndChannel($parent, $classId, $channel);
            }
        }

        return $outputDefinition;
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/reset-output-config')]
    public function resetOutputConfigAction(Request $request)
    {
        $this->checkBundlePermission();

        try {
            $config = $this->getOutputDefinition(ParameterBagHelper::getInt($request->query, 'config_id'));
            if ($request->query->has('object_id')) {
                $object = $this->getObjectIfAllowed(ParameterBagHelper::getInt($request->query, 'object_id'), 'save');
                if ((int) $config->getObjectId() !== (int) $object->getId()) {
                    throw new AccessDeniedHttpException('Output configuration does not belong to the given object.');
                }
            } else {
                $this->getObjectIfAllowed((int) $config->getObjectId(), 'save');
            }

            $config->delete();

            return $this->jsonResponse(['success' => true]);
        } catch (\Exception $e) {
            Logger::err($e->getMessage());

            return $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/get-output-config')]
    public function getOutputConfigAction(Request $request)
    {
        $this->checkBundlePermission();

        try {
            $config = $this->getOutputDefinition(ParameterBagHelper::getInt($request->query, 'config_id'));
            if ($request->query->has('object_id')) {
                $object = $this->getObjectIfAllowed(ParameterBagHelper::getInt($request->query, 'object_id'), 'view');
                $this->assertConfigBelongsTo($config, $object);
            } else {
                $this->getObjectIfAllowed((int) $config->getObjectId(), 'view');
            }

            $objectClass = ClassDefinition::getById($config->getClassId());
            $configuration = json_decode($config->getConfiguration());
            $configuration = $this->doGetAttributeLabels($configuration, $objectClass);

            $config->setConfiguration($configuration);

            return $this->jsonResponse(['success' => true, 'outputConfig' => $config]);
        } catch (\Exception $e) {
            Logger::err($e);

            return $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/get-or-create-output-config')]
    public function getOrCreateOutputConfigAction(Request $request)
    {
        $this->checkBundlePermission();

        try {
            $config = OutputDefinition::getById(ParameterBagHelper::getInt($request->query, 'config_id'));
            $class = null;
            $object = null;
            if ($config) {
                if ($request->query->has('objectId')) {
                    $objectId = ParameterBagHelper::getInt($request->query, 'objectId');
                    $object = $this->getObjectIfAllowed($objectId, 'view');
                    $this->assertConfigBelongsTo($config, $object);
                } else {
                    $this->getObjectIfAllowed((int) $config->getObjectId(), 'view');
                }
            } else {
                if ($request->query->has('class_id')) {
                    $class = ClassDefinition::getByName($request->query->getString('class_id'));
                }
                if (!$class) {
                    $className = $request->query->getString('class_id');

                    throw new NotFoundHttpException('Class ' . $className . self::NOT_FOUND_SUFFIX);
                }

                $object = $this->getObjectIfAllowed(ParameterBagHelper::getInt($request->query, 'objectId'), 'view');
                $config = OutputDefinition::getByObjectIdClassIdChannel(
                    $object->getId(),
                    $class->getId(),
                    $request->query->getString('channel')
                );
            }

            if ($config) {
                $objectClass = ClassDefinition::getById($config->getClassId());
                $configuration = json_decode($config->getConfiguration());
                $configuration = $this->doGetAttributeLabels($configuration, $objectClass);
                $config->setConfiguration($configuration);

                return $this->jsonResponse(['success' => true, 'outputConfig' => $config]);
            } else {
                if (!$object instanceof AbstractObject || !$object->isAllowed('save', $this->getPimcoreUser())) {
                    throw new AccessDeniedHttpException('Missing save permission on data object.');
                }

                $config = new OutputDefinition();
                $config->setChannel($request->query->getString('channel'));
                $config->setClassId($class->getId());
                $config->setObjectId($object->getId());
                $config->save();

                return $this->jsonResponse(['success' => true, 'outputConfig' => $config]);
            }
        } catch (\Exception $e) {
            Logger::err($e->getMessage());

            return $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param \stdClass[]|null $configuration
     * @param ClassDefinition $objectClass
     *
     * @return array
     */
    private function doGetAttributeLabels($configuration, $objectClass, bool $sort = false)
    {
        $newConfiguration = [];
        if (!empty($configuration)) {
            foreach ($configuration as $c) {
                $newConfig = $c;
                if (!empty($newConfig->label)) {
                    $newConfig->text = $newConfig->label;
                } else {
                    $def = null;
                    if (isset($newConfig->attribute)) {
                        $def = $this->getFieldDefinition($newConfig->attribute, $objectClass);
                    }

                    if ($def) {
                        $newConfig->text = $this->translator->trans($def->getTitle(), [], 'admin');
                    }

                    if (isset($newConfig->dataType) && $newConfig->dataType == 'system' && isset($newConfig->attribute)) {
                        $newConfig->text = $newConfig->attribute;
                    }
                }

                $children = $this->doGetAttributeLabels($c->childs, $objectClass, $sort);
                if ($sort) {
                    $this->sortAttributes($children);
                }

                $newConfig->childs = $children;
                $newConfiguration[] = $newConfig;
            }
        }

        if ($sort) {
            $this->sortAttributes($newConfiguration);
        }

        return $newConfiguration;
    }

    private function sortAttributes(array &$attributes)
    {
        //@todo only sort if enabled in config...
        usort($attributes, function ($a1, $a2) {
            return strcmp($a1->text, $a2->text);
        });
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/get-attribute-labels')]
    public function getAttributeLabelsAction(Request $request)
    {
        $this->checkBundlePermission();

        $configration = json_decode($request->request->getString('configuration'));
        $class = ClassDefinition::getById($request->request->getString('classId'));

        $configration = $this->doGetAttributeLabels($configration, $class);

        return $this->jsonResponse(['configuration' => $configration]);
    }

    /**
     * @param string $attributeName
     * @param ClassDefinition $objectClass
     *
     * @return ClassDefinition\Data|null
     */
    private function getFieldDefinition($attributeName, $objectClass)
    {
        $brickType = null;
        $brickKey = null;
        $attributeParts = explode('~', $attributeName);

        if (substr($attributeName, 0, 1) == '~') {
            // key value, ignore for now
        } elseif (count($attributeParts) > 1) {
            $brickType = $attributeParts[0];
            $brickKey = $attributeParts[1];
        }

        $def = null;
        $classificationPrefix = '#cs#';

        if (substr($attributeName, 0, strlen($classificationPrefix)) == $classificationPrefix) {
            $attributeName = substr($attributeName, strlen($classificationPrefix));
            $classificationKeyParts = explode('#', $attributeName);
            $classificationKeyId = $classificationKeyParts[0];

            if (!empty($classificationKeyId)) { // for localized classification store attributes, such as #cs##Ba the key will be empty.
                if ($keyConfig = KeyConfig::getById((int) $classificationKeyId)) {
                    $def = \Pimcore\Model\DataObject\Classificationstore\Service::getFieldDefinitionFromKeyConfig($keyConfig);
                }
            }
        } elseif ($brickKey && strpos($brickType, '?') === 0) {
            $definitionJson = substr($brickType, 1);
            $brickInfos = json_decode($definitionJson);
            $containerKey = $brickInfos->containerKey;
            $brickfield = $brickInfos->brickfield;

            try {
                $brickDef = Definition::getByKey($containerKey);
                $def = $brickDef->getFieldDefinition($brickKey);
                if (empty($def)) {
                    $lf = $brickDef->getFieldDefinition('localizedfields');
                    if ($lf instanceof ClassDefinition\Data\Localizedfields) {
                        $def = $lf->getFieldDefinition($brickfield);
                    }
                }
            } catch (\Exception $e) {
                Logger::err($e);
            }
        } else {
            $def = $objectClass->getFieldDefinition($attributeName);
        }

        if (!$def && !empty($brickType)) {
            try {
                $def = Definition::getByKey($brickType);
                $def = $def->getFieldDefinition($brickKey);
            } catch (\Exception $e) {
                Logger::err($e);
            }
        }

        if (empty($def)) {
            $lf = $objectClass->getFieldDefinition('localizedfields');
            if ($lf instanceof ClassDefinition\Data\Localizedfields) {
                $def = $lf->getFieldDefinition($attributeName);
            }
        }

        return $def;
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/get-field-definition')]
    public function getFieldDefinitionAction(Request $request)
    {
        $this->checkBundlePermission();

        try {
            $objectClass = ClassDefinition::getById($request->query->getString('class_id'));
            $def = $this->getFieldDefinition($request->query->getString('key'), $objectClass);

            return $this->jsonResponse(['success' => true, 'fieldDefinition' => $def]);
        } catch (\Exception $e) {
            Logger::err($e->getMessage());

            return $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param Request $request
     *
     * @return JsonResponse
     */
    #[Route('/save-output-config')]
    public function saveOutputConfigAction(Request $request, EventDispatcherInterface $eventDispatcher)
    {
        $this->checkBundlePermission();

        try {
            $object = $this->getObjectIfAllowed(ParameterBagHelper::getInt($request->request, 'object_id'), 'save');
            $config = $this->getOutputDefinition(ParameterBagHelper::getInt($request->request, 'config_id'));
            $this->assertConfigBelongsTo($config, $object);

            if ((int) $config->getObjectId() !== (int) $object->getId()) {
                $newConfig = new OutputDefinition();
                $newConfig->setChannel($config->getChannel());
                $newConfig->setClassId($config->getClassId());
                $newConfig->setObjectId($object->getId());
                $config = $newConfig;
            }

            $configJson = $request->request->getString('config');
            $config->setConfiguration($configJson);

            $event = new SaveConfigEvent($config);
            $eventDispatcher->dispatch($event, OutputDataConfigToolkitEvents::SAVE_CONFIG_EVENT);

            if ($event->doSortAttributes()) {
                $objectClass = ClassDefinition::getById($config->getClassId());
                $configuration = json_decode($configJson);
                $configuration = $this->doGetAttributeLabels($configuration, $objectClass, true);
                $configJson = json_encode($configuration);
                $config->setConfiguration($configJson);
            }
            $config->save();

            return $this->jsonResponse(['success' => true]);
        } catch (\Exception $e) {
            Logger::err($e->getMessage());

            return $this->jsonResponse(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function checkBundlePermission(): void
    {
        $user = $this->getPimcoreUser();
        if (!$user instanceof User || !$user->isAllowed(self::BUNDLE_PERMISSION)) {
            throw new AccessDeniedHttpException('Missing permission for output data configurations.');
        }
    }

    /**
     * Loads the data object and checks the given permission of the current user on it.
     *
     * @throws NotFoundHttpException
     * @throws AccessDeniedHttpException
     */
    private function getObjectIfAllowed(int $objectId, string $permission): AbstractObject
    {
        $object = AbstractObject::getById($objectId);
        if (!$object instanceof AbstractObject) {
            throw new NotFoundHttpException('Data Object with ID ' . $objectId . self::NOT_FOUND_SUFFIX);
        }

        if (!$object->isAllowed($permission, $this->getPimcoreUser())) {
            throw new AccessDeniedHttpException('Missing ' . $permission . ' permission on data object.');
        }

        return $object;
    }

    /**
     * @throws NotFoundHttpException
     */
    private function getOutputDefinition(int $configId): OutputDefinition
    {
        $config = OutputDefinition::getById($configId);
        if (!$config instanceof OutputDefinition) {
            throw new NotFoundHttpException('Output configuration with ID ' . $configId . self::NOT_FOUND_SUFFIX);
        }

        return $config;
    }

    /**
     * Ensures that the output configuration is defined on the object itself or on one of its ancestors,
     * i.e. that it is the configuration the object uses or inherits.
     *
     * @throws AccessDeniedHttpException
     */
    private function assertConfigBelongsTo(OutputDefinition $config, AbstractObject $object): void
    {
        $configObjectId = (int) $config->getObjectId();
        $current = $object;
        while ($current instanceof AbstractObject) {
            if ((int) $current->getId() === $configObjectId) {
                return;
            }
            $current = $current->getParent();
        }

        throw new AccessDeniedHttpException('Output configuration does not belong to the given object.');
    }

    /**
     * @param Request $request
     *
     * @return ClassDefinition\Listing
     */
    private function getFilteredClassDefinitionList(Request $request): ClassDefinition\Listing
    {
        $classList = new ClassDefinition\Listing();

        if ($request->request->has('class_id')) {
            $classList->setCondition('id = ?', $request->request->getString('class_id'));
        } elseif (!empty($this->defaultGridClasses)) {
            $allowedClassIds = [];
            foreach ($this->defaultGridClasses as $allowedClass) {
                $classNamespace = 'Pimcore\\Model\\DataObject\\';
                $allowedClassArr = explode('\\', $allowedClass);
                $allowedClassFull = $classNamespace . array_pop($allowedClassArr);
                if (class_exists($allowedClassFull)) {
                    $allowedClassIds[] = call_user_func([$allowedClassFull, 'classId']);
                } else {
                    $allowedClassIds[] = $allowedClass;
                }
            }
            $classList->addConditionParam("id IN ('" . implode("','", $allowedClassIds) . "')");
        }

        return $classList;
    }

    /**
     * @param string[] $defaultGridClasses
     *
     * @return $this
     */
    public function setDefaultGridClasses(array $defaultGridClasses): static
    {
        $this->defaultGridClasses = $defaultGridClasses;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getDefaultGridClasses(): array
    {
        return $this->defaultGridClasses;
    }

    /**
     * @return bool
     */
    public function getOrderByName(): bool
    {
        return $this->orderByName;
    }

    /**
     * @param bool $orderByName
     *
     * @return $this
     */
    public function setOrderByName(bool $orderByName): static
    {
        $this->orderByName = $orderByName;

        return $this;
    }
}
