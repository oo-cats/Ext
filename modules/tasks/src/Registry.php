<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Local\Ext\Common\Input;

final class Registry extends \Local\Ext\Common\Registry
{
    public function normalize(string $kind, array $binding): array
    {
        Input::fields($binding, ['typeKey', 'typeVersion', 'params'], ['typeKey', 'typeVersion', 'params']);
        $key = Input::typeKey($binding['typeKey']);
        $version = Input::integer($binding['typeVersion'], 'typeVersion');
        $registered = $this->require($kind, $key, $version);

        return ['typeKey' => $key, 'typeVersion' => $version, 'params' => (object) Input::schema(
            Input::object($binding['params'], 'params'), $registered['definition']['paramsSchema'], 'params')];
    }
}
