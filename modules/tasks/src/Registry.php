<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Local\Ext\Common\Input;

final class Registry extends \Local\Ext\Common\Registry
{
    public function schedule(array $binding): array
    {
        $params = (array) $binding['params'];
        if ($binding['typeKey'] === 'conditions.combine') {
            $sources = [];
            $periodic = false;
            $historical = true;
            foreach ($params['conditions'] as $child) {
                $plan = $this->schedule((array) $child);
                foreach ($plan['sources'] as [$kind, $id]) {
                    $sources[$kind.':'.$id] = [$kind, $id];
                }
                $periodic = $periodic || $plan['periodic'];
                $historical = $historical && $plan['historical'];
            }
            return ['sources' => array_values($sources), 'periodic' => $periodic, 'historical' => $historical];
        }
        $provider = $this->find('conditions', $binding['typeKey'], $binding['typeVersion'])['provider'] ?? null;
        $plan = $provider instanceof ConditionSchedule
            ? $provider->schedule($params)
            : ['sources' => [], 'periodic' => true, 'historical' => false];
        foreach (PostRechecks::sources($binding) as $source) {
            $plan['sources'][] = [PostRechecks::SOURCE, $source];
        }

        return $plan;
    }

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
