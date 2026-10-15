<?php
namespace Database\Seeders;
use App\Models\Barangay;
use App\Models\Cluster;
use Illuminate\Database\Seeder;

class OrgSeeder extends Seeder {
    public function run(): void {
        // Official Tangub City org from "Barangay Clusters.txt" + "Tangub City Barangays.txt".
        // Canonical barangay names use the Barangays file. Cluster file shorthands normalized:
        // HOYOYOY->Hoyohoy, KAUSWAGAN->Kausawagan, STA. MARIA->Santa Maria (Baga),
        // STO. NINO->Santo Nino, SAN APO->San Apolinario, STA. CRUZ->Santa Cruz,
        // BARANGAY 5->Barangay V, BARANGAY I/II/...->full Poblacion names.
        // NOTE: Minsubong + Silangit were absent from the Clusters file; assigned to
        // Cluster 2 and Cluster 7 respectively — please confirm reassignment if needed
        // (admin can move via POST /api/barangays).
        $clusters = [
            ['name' => 'Cluster 1', 'code' => 'C1', 'barangays' => [
                'Sumirap', 'Tugas', 'Guinabot', 'Balatacan', 'Bocator', 'San Vicente',
            ]],
            ['name' => 'Cluster 2', 'code' => 'C2', 'barangays' => [
                'Simasay', 'Matugnao', 'Paiton', 'Sicot', 'Owayan', 'Minsubong',
            ]],
            ['name' => 'Cluster 3', 'code' => 'C3', 'barangays' => [
                'Lorenzo Tan', 'Pangabuan', 'Panalsalan', 'Guinalaban', 'Bintana',
            ]],
            ['name' => 'Cluster 4', 'code' => 'C4', 'barangays' => [
                'Aquino', 'Labuyo', 'Prenza', 'Caniangan', 'Taguite', 'San Antonio',
            ]],
            ['name' => 'Cluster 5', 'code' => 'C5', 'barangays' => [
                'Villaba', 'Banglay', 'Hoyohoy', 'Salimpuno', 'Tituron', 'Capalaran',
            ]],
            ['name' => 'Cluster 6', 'code' => 'C6', 'barangays' => [
                'Barangay I - City Hall (Poblacion)', 'Barangay II - Marilou Annex (Poblacion)',
                'Barangay III- Market Kalubian (Poblacion)', 'Barangay IV - St. Michael (Poblacion)',
                'Migcanaway', 'Mantic',
            ]],
            ['name' => 'Cluster 7', 'code' => 'C7', 'barangays' => [
                'Santa Maria (Baga)', 'Silanga', 'Maloro', 'Isidro D. Tan (Dimalooc)', 'Silangit',
            ]],
            ['name' => 'Cluster 8', 'code' => 'C8', 'barangays' => [
                'Barangay VI - Lower Polao (Poblacion)', 'Barangay VII - Upper Polao (Poblacion)',
                'Kausawagan', 'Lumban', 'Manga',
            ]],
            ['name' => 'Cluster 9', 'code' => 'C9', 'barangays' => [
                'Catagan', 'Santo Nino', 'Baluc', 'Kimat', 'Bongabong',
            ]],
            ['name' => 'Cluster 10', 'code' => 'C10', 'barangays' => [
                'Barangay V - Malubog (Poblacion)', 'San Apolinario', 'Santa Cruz', 'Maquilao', 'Garang',
            ]],
        ];
        foreach ($clusters as $c) {
            $cluster = Cluster::firstOrCreate(['code' => $c['code']], ['name' => $c['name']]);
            if ($cluster->name !== $c['name']) { $cluster->name = $c['name']; $cluster->save(); }
            foreach ($c['barangays'] as $b) {
                $barangay = Barangay::firstOrCreate(['name' => $b], ['cluster_id' => $cluster->id]);
                if ($barangay->cluster_id !== $cluster->id) { $barangay->cluster_id = $cluster->id; $barangay->save(); }
            }
        }
    }
}
