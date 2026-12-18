<?php
/**
 * This code is licensed under AGPLv3 license or Afterlogic Software License
 * if commercial version of the product was purchased.
 * For full statements of the licenses see LICENSE-AFTERLOGIC and LICENSE-AGPL3 files.
 */

namespace Afterlogic\DAV\FS;

use Aurora\System\Api;
use RuntimeException;
use Sabre\DAV\PropPatch;
/**
 * @license https://www.gnu.org/licenses/agpl-3.0.html AGPL-3.0
 * @license https://afterlogic.com/products/common-licensing Afterlogic Software License
 * @copyright Copyright (c) 2019, Afterlogic Corp.
 */
trait PropertyStorageTrait
{
    protected $supportedProperties = [
        'Owner',
        'Name',
        'ExtendedProps',
    ];

    public function getProperty($sName)
    {
        $aData = $this->getResourceData();
        return isset($aData['properties'][$sName]) ? $aData['properties'][$sName] : null;
    }

    public function setProperty($sName, $mValue)
    {
        $this->modifyNodeResourceData(function (array $data) use ($sName, $mValue) {
            $data['properties'][$sName] = $mValue;
            return $data;
        });
    }

    /**
     * Updates properties on this node,
     *
     * @param array $properties
     * @see Sabre\DAV\IProperties::updateProperties
     * @return bool|array
     */
    public function updateProperties($properties)
    {
        $this->modifyNodeResourceData(function (array $data) use ($properties) {
            foreach ($properties as $name => $value) {
                if ($value === null) {
                    unset($data['properties'][$name]);
                } else {
                    $data['properties'][$name] = $value;
                }
            }
            return $data;
        });
        return true;
    }

    /**
     * Returns a list of properties for this nodes.;
     *
     * The properties list is a list of propertynames the client requested, encoded as xmlnamespace#tagName, for example: http://www.example.org/namespace#author
     * If the array is empty, all properties should be returned
     *
     * @param array $properties
     * @return array
     */
    public function getProperties($properties)
    {
        $resourceData = $this->getResourceData();

        // if the array was empty, we need to return everything
        if (!$properties) {
            return $resourceData['properties'];
        }

        $props = [];
        foreach ($properties as $property) {
            if (isset($resourceData['properties'][$property])) {
                $props[$property] = $resourceData['properties'][$property];
            }
        }

        return $props;
    }

    /**
     * Returns the path to the resource file
     *
     * @return string
     */
    public function getResourceInfoPath()
    {
        $parentDir = '';
        if ($this->path) {
            list($parentDir) = \Sabre\Uri\split($this->path);
        }

        return $parentDir . '/.sabredav';
    }

    public function getData($string) 
    {
        $result = json_decode($string, true);
        $json = json_last_error() === JSON_ERROR_NONE ? $result : false;

        if ($json !== false) {
            $data = $json;
        } else {
            // Unserializing and checking if the resource file contains data for this file
            $data = @unserialize($string, ['allowed_classes' => false]);
            if ($data === false && $string !== 'b:0;') {
                $data = [];
            }
        }

        return is_array($data) ? $data : [];
     }

    public function readResourceData($path)
    {
        return $this->withResourceDataLock($path, LOCK_SH, function () use ($path) {
            return $this->readLockedResourceData($path);
        });
    }

    private function readLockedResourceData($path)
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return [];
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read DAV resource metadata');
        }
        return $this->getData($contents);
    }

    /**
     * Returns all the stored resource information
     *
     * @return array
     */
    public function getResourceData()
    {
        $path = $this->getResourceInfoPath();
        if (!file_exists($path)) {
            return ['properties' => []];
        }
        return $this->getNodeResourceData($this->readResourceData($path), $this->getName());
    }

    private function getNodeResourceData(array $resources, $name)
    {
        $data = $resources[$name] ?? [];
        if (!isset($data['properties'])) {
            $data['properties'] = [];
        }
        return $data;
    }

    /**
     * Updates the resource information
     *
     * @param array $newData
     * @return void
     */
    public function putResourceData(array $newData)
    {
        $this->mutateResourceDataFile($this->getResourceInfoPath(), function (array $data) use ($newData) {
            $data[$this->getName()] = $newData;
            return $data;
        });
    }

    protected function modifyNodeResourceData(callable $modify)
    {
        $name = $this->getName();
        $this->mutateResourceDataFile($this->getResourceInfoPath(), function (array $data) use ($name, $modify) {
            $data[$name] = $modify($this->getNodeResourceData($data, $name));
            return $data;
        });
    }

    /**
     * @return bool
     */
    public function deleteResourceData()
    {
        $path = $this->getResourceInfoPath();
        if (!file_exists($path)) {
            return true;
        }

        $this->mutateResourceDataFile($path, function (array $data) {
            unset($data[$this->getName()]);
            return $data;
        });
        return true;
    }

    /**
     * The optional writer receives the encoded metadata while the exclusive lock is held.
     */
    public function mutateResourceDataFile($path, callable $modify, ?callable $write = null): void
    {
        $this->withResourceDataLock($path, LOCK_EX, function () use ($path, $modify, $write) {
            $original = $this->readLockedResourceData($path);
            $updated = $modify($original);
            if ($updated === $original) {
                return;
            }
            $json = json_encode($updated, JSON_THROW_ON_ERROR);
            if ($write !== null) {
                $write($json);
            } elseif (file_put_contents($path, $json) !== strlen($json)) {
                throw new RuntimeException('Could not write DAV resource metadata');
            }
        });
    }

    private function withResourceDataLock($path, int $mode, callable $operation)
    {
        $dataPath = realpath(Api::DataPath());
        $directory = realpath(dirname($path));
        if ($dataPath === false || $directory === false) {
            throw new RuntimeException('Could not locate the DAV resource metadata directory');
        }

        $lockDirectory = $dataPath . DIRECTORY_SEPARATOR . '.dav-metadata-locks';
        if (!is_dir($lockDirectory) && !@mkdir($lockDirectory, 0770) && !is_dir($lockDirectory)) {
            throw new RuntimeException('Could not create the DAV metadata lock directory');
        }

        $prefix = rtrim($dataPath, '/\\') . DIRECTORY_SEPARATOR;
        $key = strpos($directory, $prefix) === 0 ? substr($directory, strlen($prefix)) : $directory;
        $key = str_replace('\\', '/', $key);
        if (PHP_OS_FAMILY === 'Windows') {
            $key = strtolower($key);
        }

        // Replacing a sidecar does not replace its lock. Shards bound the number of lock files.
        $lockPath = $lockDirectory . DIRECTORY_SEPARATOR . substr(hash('sha256', $key), 0, 3) . '.lock';
        $handle = fopen($lockPath, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Could not open the DAV metadata lock');
        }
        try {
            if (!flock($handle, $mode)) {
                throw new RuntimeException('Could not lock DAV resource metadata');
            }
            return $operation();
        } finally {
            fclose($handle);
        }
    }

    public function propPatch(PropPatch $propPatch)
    {
        $propPatch->handle($this->supportedProperties, function ($mutations) {
            $this->updateProperties($mutations);

            return true;
        });
    }
}
