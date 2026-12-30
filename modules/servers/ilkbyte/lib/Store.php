<?php

use WHMCS\Database\Capsule;

/** WHMCS hizmeti <-> İlkbyte sunucusu eşlemesi. Sahiplik bilgisinin tek kaynağı. */
class IlkbyteStore
{
    const TABLE = 'mod_ilkbyte_services';

    private static function table()
    {
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            Capsule::schema()->create(self::TABLE, function ($t) {
                $t->unsignedInteger('serviceid')->primary();
                $t->unsignedInteger('serverid');
                $t->string('name', 64);
                // Bir sunucu yalnız tek hizmete bağlanabilir.
                $t->unique(['serverid', 'name']);
            });
        }
        return Capsule::table(self::TABLE);
    }

    public static function get($serviceId)
    {
        return self::table()->where('serviceid', (int) $serviceId)->first();
    }

    public static function byName($serverId, $name)
    {
        return self::table()->where('serverid', (int) $serverId)->where('name', $name)->first();
    }

    public static function forServer($serverId)
    {
        return self::table()->where('serverid', (int) $serverId)->get();
    }

    public static function save($serviceId, $serverId, $name)
    {
        $row = ['serverid' => (int) $serverId, 'name' => $name];
        if (self::get($serviceId)) {
            self::table()->where('serviceid', (int) $serviceId)->update($row);
        } else {
            self::table()->insert(['serviceid' => (int) $serviceId] + $row);
        }
    }

    public static function delete($serviceId)
    {
        self::table()->where('serviceid', (int) $serviceId)->delete();
    }
}
