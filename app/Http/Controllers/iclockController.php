<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class IclockController extends Controller
{
    public function receiveRecords(Request $request)
    {
        /**
         * Contoh data POST dari fingerprint:
         * PIN=10033\tDateTime=2026-01-21 17:38:37\tStatus=0\tVerify=1
         */

        $sn = $request->get('SN') ?? $request->get('sn') ?? null;
        $rawData = $request->getContent();

        if (!$rawData) {
            return response('OK');
        }

        $lines = explode("\n", trim($rawData));

        foreach ($lines as $line) {

            // parsing data iclock
            parse_str(str_replace("\t", "&", trim($line)), $data);

            if (!isset($data['PIN']) || !isset($data['DateTime'])) {
                continue;
            }

            $employeeId = $data['PIN'];
            $timestamp  = Carbon::parse($data['DateTime']);
            $status     = isset($data['Status']) ? (int)$data['Status'] : 0;
            $verify     = isset($data['Verify']) ? (int)$data['Verify'] : 1;

            DB::beginTransaction();

            try {

                /**
                 * 1️⃣ INSERT ke attendances (LOG INTERNAL ADMS LINUX)
                 */
                DB::table('attendances')->insert([
                    'sn'           => $sn,
                    'table'        => 'ATTLOG',
                    'stamp'        => 9999,
                    'employee_id'  => $employeeId,
                    'timestamp'    => $timestamp,
                    'verify_mode'  => $verify,
                    'inout_mode'   => $status,
                    'work_code'    => 0,
                    'status1'      => 0,
                    'status2'      => 1,
                    'status3'      => 0,
                    'status4'      => 0,
                    'status5'      => 0,
                    'created_at'   => now(),
                    'updated_at'   => now(),
                ]);

                /**
                 * 2️⃣ CARI userinfo (WAJIB untuk kompatibilitas Windows)
                 */
                $user = DB::table('userinfo')
                    ->where('badgenumber', $employeeId)
                    ->first();

                /**
                 * 3️⃣ JIKA BELUM ADA → BUAT OTOMATIS
                 */
                if (!$user) {
                    $userId = DB::table('userinfo')->insertGetId([
                        'badgenumber' => $employeeId,
                        'name'        => 'AUTO-' . $employeeId,
                        'SN'          => $sn,
                        'UTime'       => now(),
                    ]);
                } else {
                    $userId = $user->id;
                }

                /**
                 * 4️⃣ INSERT ke clockinout (FORMAT ADMS WINDOWS)
                 */
                DB::table('clockinout')->insert([
                    'userid'     => $userId,
                    'checktime'  => $timestamp,
                    'checktype'  => $status,   // 0=IN, 1=OUT
                    'verifycode' => $verify,
                    'SN'         => $sn,
                    'sensorid'   => 1,
                    'WorkCode'   => 0,
                    'Reserved'   => 0,
                ]);

                DB::commit();

            } catch (\Throwable $e) {
                DB::rollBack();

                // LOG ERROR (SANGAT DISARANKAN)
                \Log::error('ICLOCK ERROR', [
                    'error' => $e->getMessage(),
                    'line'  => $line
                ]);
            }
        }

        return response('OK');
    }
}
