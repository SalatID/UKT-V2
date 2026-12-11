<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Nilai;
use App\Models\Ts;
use App\Models\Kelompok;
use App\Models\Penilai;
use App\Models\Jurus;
use App\Models\SummaryNilai;
use App\Models\SummaryNilaiDetail;
use App\Models\Peserta;
use App\Models\EventMaster;
use Barryvdh\DomPDF\Facade\Pdf;
use DB;
use Queue;
use Validator;

class NilaiController extends Controller
{

    /** @var string|null cache placeholder foto (data URI) */
    private $placeholderFotoUri = null;

    public function index()
    {
        $dataNilai = [];
        $param =[];
        if(count(request()->all())>0){
            $this->nilai = new Nilai();
            $params = array_filter(request()->all(),function($key){
                return in_array($key,$this->nilai->fillable)!==false && request($key)!==null;
            },ARRAY_FILTER_USE_KEY);
            // dd($params);
            // $params = array_filter($params, fn($value) => !is_null($value) && $value !== '');
            $dataNilai = Nilai::select('nilai.*')->where($params);
            // if(request('ts_id')!=null) $dataNilai = $dataNilai->join('peserta','peserta.id','nilai.peserta_id')->where('peserta.ts_awal_id',request('ts_id'));
            if(request()->has('event_alias')){
                $event = EventMaster::where('event_alias',request('event_alias'))->first();
                $dataNilai = $dataNilai->where('event_id',$event->id);
                $param = [['event_id',$event->id]];
            }
            if(request()->has('event_id') && request('event_id')!=null){
                $dataNilai = $dataNilai->where('event_id',request('event_id'));
                $param =[ ['event_id',request('event_id')]];
            }
            if(request()->has('ts_id') && request('ts_id')!=null){
                $dataNilai = $dataNilai->whereHas('data_peserta',function($q){
                    $q->where('ts_awal_id',request('ts_id'));
                });
            }
            $dataNilai = $dataNilai->get();
        }
        $ts = Ts::all();
        $kelompok = Kelompok::where($param)->get();
        $penilai = Penilai::where($param)->get();
        $jurus = Jurus::where('parent_id','!=','0')->where($param)->get();
        return view('admin.nilai.index',compact('dataNilai','ts','kelompok','penilai','jurus'));
    }
    public function calculateNilai($eventId)
    {
        // $this->user = auth()->user();
        // return Queue::push(new \App\Jobs\CalculateNilaiJob(auth()->user()));  
        // \DB::enableQueryLog();       
        // $data = Nilai::select('peserta.name','peserta.no_peserta','peserta.id as peserta_id','peserta.ts_awal_id as ts_id','d.name as nama_jurus','d.id as jurus_id','nilai.event_id','e.no_sertifikat',DB::raw('sum(nilai)nilai,COUNT(c.id)jurus_dinilai'))
        //         ->join('peserta','peserta.id','nilai.peserta_id')
        //         ->join('jurus as c',function($q){
        //             $q->on('c.id','nilai.jurus_id');
        //             // $q->on('c.deleted_at',DB::raw("null"));
        //         })
        //         ->join('jurus as d',function($q){
        //             $q->on('d.id','c.parent_id');
        //             // $q->on('d.deleted_at',DB::raw("null"));
        //         })
        //         ->join('event as e','e.id','nilai.event_id')
        //         ->whereNull('peserta.deleted_at')
        //         ->whereNull('c.deleted_at')
        //         ->whereNull('d.deleted_at')
        //         ->groupBy('peserta.id','peserta.name','d.name','d.id','nilai.event_id','peserta.ts_awal_id','e.no_sertifikat','peserta.no_peserta')
        //         ->orderBy('peserta.id')
        //         ->where('nilai.event_id',$eventId)
        //         // ->where('peserta.id',520)
        //         ->get()->toArray();
        $query = "SELECT `peserta`.`name`, `peserta`.`no_peserta`, `peserta`.`id` as `peserta_id`, `peserta`.`ts_awal_id` as `ts_id`, `d`.`name` as `nama_jurus`, `d`.`id` as `jurus_id`, `nilai`.`event_id`, `e`.`no_sertifikat`, sum(nilai)nilai,COUNT(c.id)jurus_dinilai 
        FROM (
            SELECT MAX(nilai) AS nilai,a.peserta_id,a.event_id,a.jurus_id
            FROM nilai a
            GROUP BY a.peserta_id,a.event_id,a.jurus_id
        ) AS `nilai` 
        inner join `peserta` on `peserta`.`id` = `nilai`.`peserta_id` 
         INNER JOIN `jurus` as `c` on `c`.`id` = `nilai`.`jurus_id` and `c`.`deleted_at` IS NULL 
        inner join `jurus` as `d` on `d`.`id` = `c`.`parent_id` and `d`.`deleted_at` IS NULL 
        inner join `event` as `e` on `e`.`id` = `nilai`.`event_id` 
        where `peserta`.`deleted_at` is null AND  `nilai`.`event_id` = ?
        group by `peserta`.`id`, `peserta`.`name`, `d`.`name`, `d`.`id`, `nilai`.`event_id`, `peserta`.`ts_awal_id`, `e`.`no_sertifikat`, `peserta`.`no_peserta` 
        order by `peserta`.`id` asc";
        $data = json_decode(json_encode(DB::select($query,[$eventId])),true);
                // dd(\DB::getQueryLog());
                // dd($data);
        $sum_nilai=[];
        $peserta_id='';
        $insM = '';
        $insD = '';
        $summary='';
        $this->summary_nilai = new SummaryNilai();
        $this->summary_nilai_detail = new SummaryNilaiDetail();
        $this->summary_nilai->where('event_id',$eventId)->delete();
        $this->summary_nilai_detail->where('event_id',$eventId)->delete();
        // dd($data);
        foreach($data as $key =>$value){
            if( $peserta_id!=$value['peserta_id']){
                $p = array_filter($value,function($key){
                    return in_array($key,$this->summary_nilai->fillable)!==false;
                },ARRAY_FILTER_USE_KEY);
                $p['no_sertifikat']=$value['no_peserta'].$p['no_sertifikat'];
                // dd($p);
                $summary = SummaryNilai::where(['event_id'=>$p['event_id'],'peserta_id'=>$p['peserta_id']]);
                if($summary->exists()){
                    $p['updated_user']=auth()->user()->id;
                    $insM = $summary->update($p);
                } else {
                    $p['created_user']=auth()->user()->id;
                    $insM = SummaryNilai::create($p);
                }
            }
            $params = array_filter($value,function($key){
                return in_array($key,$this->summary_nilai_detail->fillable)!==false;
            },ARRAY_FILTER_USE_KEY);
            // dd($this->summary_nilai_detail->averageParams($value['jurus_id'],$value['ts_id']));
            $params['nilai']=$this->summary_nilai_detail->averageParams($value['jurus_id'],$value['ts_id'])!=0?round($params['nilai']/$this->summary_nilai_detail->averageParams($value['jurus_id'],$value['ts_id']),1):0; 
            $params['total_jurus']=$this->summary_nilai_detail->averageParams($value['jurus_id'],$value['ts_id']);
            $params['kriteria']=$this->summary_nilai_detail->criteria($params['nilai']);
            
            $summary_detail = SummaryNilaiDetail::where(['peserta_id'=>$params['peserta_id'],'jurus_id'=>$params['jurus_id']]);
            
            if($summary_detail->exists()){
                $params['updated_user']=auth()->user()->id;
                $insD = $summary_detail->update($params);
            } else {
                $params['summary_id']=$insM->id??$summary->first()->id;
                $params['created_user']=auth()->user()->id;
                $insD = SummaryNilaiDetail::create($params);
            }
            
            $peserta_id=$params['peserta_id'];
        }
        $dataPeserta = Peserta::all();

        foreach ( $dataPeserta as $value){
            Peserta::where('id',$value->id)->update([
                'ts_akhir_id'=>$value->data_ts->ts_next
            ]);
        }
    }
    public function summaryNilai()
    {
        $event = EventMaster::all();
        $kelompok = Kelompok::all();
        $eventId = null;
        $dataNilai=[];
        if(request()->has('event_alias') || request()->has('event_id')){
            if(request()->has('event_alias')){
                $event = EventMaster::where('event_alias',request('event_alias'))->first();
                
            }else {
                $event = EventMaster::where('id',request('event_id'))->first();
            }
            $kelompok = Kelompok::where('event_id',$event->id??request('event_id'))->get();
            $jurus = Jurus::where('event_id',$event->id)->where('parent_id',0)->get();
            $params =[];
            $query = "
                SELECT a.no_peserta,a.name,c.name unit, d.name komwil,e.name ts,f.name ts_akhir,b.*
                FROM peserta a
                JOIN unit c ON a.unit_id = c.id
                JOIN komwil d ON a.komwil_id = d.id
                JOIN ts e ON e.id = a.ts_awal_id
                LEFT JOIN ts f ON f.id = a.ts_akhir_id
                LEFT JOIN ( SELECT ";
                    foreach($jurus as $val ){
                        $query .= "SUM(CASE WHEN jurus_id = $val->id THEN nilai END) ".(str_replace("-","_",str_replace(" ","_",strtolower($val->name)) )).",";
                        $query .= "MAX(CASE WHEN jurus_id = $val->id THEN kriteria END) ".(str_replace("-","_",str_replace(" ","_",strtolower($val->name)) ))."_kriteria,";
                    }
            $query .=  " sum(nilai) total_nilai,
                    peserta_id
                    FROM `summary_nilai_detail`
                    where event_id=:event_id ";

                    if(request()->has('kriteria') && request('kriteria') != null){
                    $query .= " and kriteria=:kriteria ";
                    $params = array_merge($params,['kriteria'=>request('kriteria')]);
                    }
                    if(request()->has('nilai') && request('nilai') != null){
                        $query .= " and nilai<=:nilai ";
                        $params = array_merge($params,['nilai'=>request('nilai')]);
                    }
                    $query .=" GROUP BY peserta_id
                ) b ON a.id = b.peserta_id
                where a.event_id=:event_id2 and a.deleted_at is null";
                $params = array_merge($params,['event_id'=>$event->id]);
                $params = array_merge($params,['event_id2'=>$event->id]);
                if(request()->has('komwil_id') && request('komwil_id') != null){
                    $query .= " and a.komwil_id=:komwil_id";
                    $params = array_merge($params,['komwil_id'=>request('komwil_id')]);
                }
                
                if(request()->has('unit_id') && request('unit_id') != null){
                    $query .= " and a.unit_id=:unit_id";
                    $params = array_merge($params,['unit_id'=>request('unit_id')]);
                }
                if(request()->has('ts_id') && request('ts_id') != null){
                    $query .= " and a.ts_awal_id=:ts_awal_id";
                    $params = array_merge($params,['ts_awal_id'=>request('ts_id')]);
                }
                if(request()->has('kelompok_id') && request('kelompok_id') != null){
                    $query .= " and a.kelompok_id=:kelompok_id";
                    $params = array_merge($params,['kelompok_id'=>request('kelompok_id')]);
                }
                if(request()->has('innot') && request('innot')!=null){
                    if(request('innot')==1){
                        if(request('no_peserta')!=null) {
                            $query .= " and a.no_peserta in (".request('no_peserta').") ";
                            // $params = array_merge($params,['in'=>request('no_peserta')]);
                        }

                    }else{
                        if(request('no_peserta')!=null){
                            $query .= " and a.no_peserta not in (".request('no_peserta').") ";
                            // $params = array_merge($params,['in'=>request('no_peserta')]);
                        }
                    }
                }
                $query .= " and b.total_nilai is not null ";
                $query.=" order by a.name ";
                // var_dump($query);die;
                $dataNilai =DB::select( $query,$params);
                $eventId = $event->id;
            }
        return view('admin.nilai.summaryNilai',compact('dataNilai','event','kelompok','eventId'));
    }
    public function cetakSertifikat()
    {
        $event = EventMaster::all();

        // event bisa datang dari ?event_id= atau ?event_alias=
        $dataEvent = null;
        if (request()->filled('event_alias')) {
            $dataEvent = EventMaster::where('event_alias', request('event_alias'))->first();
        }
        if (!$dataEvent && request()->filled('event_id')) {
            $dataEvent = EventMaster::find(request('event_id'));
        }
        $eventId = $dataEvent->id ?? null;

        $kelompok = $eventId ? Kelompok::where('event_id', $eventId)->get() : Kelompok::all();

        return view('admin.nilai.sertifikat', compact('event', 'kelompok', 'eventId'));
    }

    public function previewSertifikat()
    {
        $validate = Validator::make(request()->all(), [
            'event_id' => 'required',
        ]);

        if ($validate->fails()) {
            foreach ($validate->errors()->getMessages() as $key => $data) {
                array_push($this->error, [
                    "name" => $key,
                    "message" => $data[0]
                ]);
            }
            return redirect()->back()->with([
                'error' => true,
                'message' => 'The given data was invalid',
                'data' => $this->error
            ]);
        }

        $dataEvent = EventMaster::find(request('event_id'));
        if (!$dataEvent) {
            return redirect()->back()->with(['error' => true, 'message' => 'Event tidak ditemukan']);
        }

        // Satu batch bisa ratusan halaman dan DomPDF menahan semua halaman di memori.
        // Tanpa ini batch besar gampang berakhir 500 (max_execution_time / memory_limit).
        @set_time_limit(0);
        $memoryLimit = $this->memoryLimitBytes();
        if ($memoryLimit !== -1 && $memoryLimit < 536870912) {
            @ini_set('memory_limit', '512M');
        }

        $muka = request('muka') ?? 'depan';
        $blangko = request('blangko') ?? 'off';
        $data = request('data') ?? 'off';
        $foto = request('foto') ?? 'off';

        $viewBlangko = $muka == 'depan' ? $dataEvent->blangko_sertifikat : $dataEvent->blangko_belakang;
        if (!$viewBlangko || !view()->exists($viewBlangko)) {
            return redirect()->back()->with([
                'error' => true,
                'message' => 'Blangko sertifikat (' . $muka . ') belum diatur untuk event ini'
            ]);
        }

        // Sumber data = PESERTA event (bukan summary_nilai), supaya sertifikat tetap
        // bisa dicetak walau peserta belum punya nilai / belum ada baris summary_nilai.
        $pesertaQuery = Peserta::where('peserta.event_id', $dataEvent->id)
            ->with(['data_event', 'data_ts', 'data_ts_akhir', 'data_komwil', 'data_unit', 'data_kelompok']);
        $this->filterPesertaSertifikat($pesertaQuery);
        $peserta = $pesertaQuery->orderBy('peserta.no_peserta')->get();

        // rincian nilai hanya dibutuhkan blangko belakang
        $summary = $peserta->isEmpty()
            ? collect()
            : SummaryNilai::with($muka == 'belakang' ? ['data_detail'] : [])
                ->where('summary_nilai.event_id', $dataEvent->id)
                ->whereIn('peserta_id', $peserta->pluck('id'))
                ->get()
                ->keyBy('peserta_id');

        // peserta tanpa summary_nilai tetap dibuatkan objek (tidak disimpan) agar view tidak berubah
        $dataSertifikat = $peserta->map(function ($row) use ($summary, $dataEvent) {
            $item = $summary->get($row->id);

            if (!$item) {
                $item = new SummaryNilai(['peserta_id' => $row->id, 'event_id' => $dataEvent->id]);
            }
            $item->setRelation('data_peserta', $row);
            if ($item->relationLoaded('data_detail')) {
                $item->setRelation('data_detail', $item->getRelation('data_detail') ?: collect());
            } else {
                $item->setRelation('data_detail', collect());
            }

            return $item;
        });

        if ($dataSertifikat->isEmpty()) {
            $totalPeserta = Peserta::where('peserta.event_id', $dataEvent->id)->count();

            return redirect()->back()->with([
                'error' => true,
                'message' => $totalPeserta === 0
                    ? 'Event ini belum punya data peserta'
                    : 'Tidak ada peserta yang cocok dengan filter (total peserta event ini: ' . $totalPeserta . ')'
            ]);
        }

        if ($foto == 'on') {
            foreach ($dataSertifikat as $item) {
                if ($item->data_peserta) {
                    $item->data_peserta->setAttribute(
                        'foto_pdf',
                        $this->fotoSertifikatDataUri($item->data_peserta->foto)
                    );
                }
            }
        }

        $orientation = in_array($dataEvent->orientation, ['portrait', 'landscape'], true)
            ? $dataEvent->orientation
            : 'portrait';

        if ($muka == 'depan') {
            $pdf = Pdf::loadView($viewBlangko, compact('dataSertifikat', 'blangko', 'foto', 'data'));
        } else {
            $pdf = Pdf::loadView($viewBlangko, compact('dataSertifikat'));
        }
        $pdf->setBasePath(public_path());
        return $pdf->setPaper('a4', $orientation)->stream('sertifikat.pdf');
    }

    /**
     * Filter peserta untuk cetak sertifikat (dipakai di dalam whereHas).
     */
    private function filterPesertaSertifikat($query)
    {
        if (request()->filled('komwil_id')) {
            $query->where('komwil_id', request('komwil_id'));
        }
        if (request()->filled('kelompok_id')) {
            $query->where('kelompok_id', request('kelompok_id'));
        }
        if (request()->filled('unit_id')) {
            $query->where('unit_id', request('unit_id'));
        }
        if (request()->filled('ts_id')) {
            $query->where('ts_awal_id', request('ts_id'));
        }
        if (request()->filled('no_peserta_from') && request()->filled('no_peserta_to')) {
            $query->whereBetween('no_peserta', [
                $this->nomorPeserta(request('no_peserta_from')),
                $this->nomorPeserta(request('no_peserta_to')),
            ]);
        }

        $nomor = array_values(array_filter(
            array_map(function ($value) {
                return $this->nomorPeserta($value);
            }, explode(',', (string) request('no_peserta', ''))),
            'strlen'
        ));
        if (count($nomor) > 0) {
            $query->whereIn('no_peserta', $nomor, 'and', (string) request('innot', '1') !== '1');
        }
    }

    /**
     * no_peserta disimpan 3 digit ("001"); input user bisa "1".
     */
    private function nomorPeserta($value)
    {
        $value = trim((string) $value);
        if ($value !== '' && ctype_digit($value) && strlen($value) < 3) {
            return str_pad($value, 3, '0', STR_PAD_LEFT);
        }

        return $value;
    }

    /**
     * Foto untuk DomPDF. Sumber tetap data_peserta->foto, hasilnya data URI (base64)
     * supaya tidak bergantung path/chroot/docroot server.
     * Urutan: 1) file lokal (public_path)  2) ambil via URL publik + cache  3) placeholder.
     */
    private function fotoSertifikatDataUri($foto)
    {
        $path = $this->resolveFotoSertifikat($foto);

        if (!$path) {
            // di sebagian server (mis. docroot public_html terpisah) foto hanya bisa
            // diakses lewat URL, tidak ada di public_path()
            $path = $this->downloadFotoSertifikat($foto);
        }

        if ($path) {
            $uri = $this->imageDataUri($path);
            if ($uri) {
                return $uri;
            }
        }

        return $this->placeholderFotoDataUri();
    }

    /**
     * Ambil foto lewat URL publik (asset) lalu simpan di cache.
     * Hasil negatif di-cache juga agar cetak 400 sertifikat tidak menunggu timeout terus.
     */
    private function downloadFotoSertifikat($foto)
    {
        if (!$foto) {
            return null;
        }

        // di dev server bawaan PHP (single worker) request ke diri sendiri bisa deadlock
        if (PHP_SAPI === 'cli-server') {
            return null;
        }

        $url = asset($foto);
        $host = parse_url($url, PHP_URL_HOST);
        // asset() memakai host request yang sedang berjalan, jadi pembandingnya juga
        $appHost = parse_url(url('/'), PHP_URL_HOST);
        if (!$host || !$appHost || strcasecmp($host, $appHost) !== 0) {
            return null;
        }

        $cacheDir = storage_path('app/sertifikat-foto');
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            return null;
        }

        $key = md5($url);
        $rawFile = $cacheDir . '/http-' . $key . '.bin';
        $missingMarker = $cacheDir . '/http-' . $key . '.missing';

        if (is_file($rawFile) && filesize($rawFile) > 0) {
            return $this->thumbnailSertifikat($rawFile);
        }
        if (is_file($missingMarker) && filemtime($missingMarker) > time() - 86400) {
            return null;
        }

        $body = $this->httpGet($url);
        if (!$body || @getimagesizefromstring($body) === false) {
            @touch($missingMarker);
            return null;
        }

        @file_put_contents($rawFile, $body);

        return $this->thumbnailSertifikat($rawFile);
    }

    /**
     * GET sederhana dengan timeout pendek (curl kalau ada).
     */
    private function httpGet($url)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return ($code === 200 && is_string($body)) ? $body : null;
        }

        $context = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $context);

        return $body === false ? null : $body;
    }

    /**
     * Gambar placeholder 3x4 sebagai data URI (tidak tergantung file di server).
     */
    private function placeholderFotoDataUri()
    {
        if ($this->placeholderFotoUri !== null) {
            return $this->placeholderFotoUri;
        }

        foreach ([public_path('assets/img/3x4.png'), public_path('assets/img/3x4.jpg')] as $path) {
            $uri = $this->imageDataUri($path);
            if ($uri) {
                return $this->placeholderFotoUri = $uri;
            }
        }

        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(300, 400);
            imagefill($img, 0, 0, imagecolorallocate($img, 236, 236, 236));
            imagerectangle($img, 0, 0, 299, 399, imagecolorallocate($img, 170, 170, 170));
            imagestring($img, 5, 95, 190, 'FOTO 3x4', imagecolorallocate($img, 120, 120, 120));
            ob_start();
            imagejpeg($img, null, 85);
            $data = ob_get_clean();
            imagedestroy($img);
            if ($data) {
                return $this->placeholderFotoUri = 'data:image/jpeg;base64,' . base64_encode($data);
            }
        }

        // PNG 1x1 abu-abu, jaring pengaman terakhir
        return $this->placeholderFotoUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    /**
     * File gambar -> "data:image/...;base64,..."
     */
    private function imageDataUri($path)
    {
        if (!is_file($path) || filesize($path) === 0) {
            return null;
        }

        $info = @getimagesize($path);
        if (!$info || empty($info['mime'])) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return null;
        }

        return 'data:' . $info['mime'] . ';base64,' . base64_encode($contents);
    }

    /**
     * Ubah path foto peserta menjadi file lokal yang aman dipakai DomPDF.
     * Mengembalikan null kalau file tidak ada / rusak / bukan gambar,
     * sehingga cetak sertifikat tidak pernah 500 gara-gara foto bermasalah.
     */
    private function resolveFotoSertifikat($foto)
    {
        if (!$foto) {
            return null;
        }

        $publicRoot = realpath(public_path());
        $path = realpath(public_path($foto));
        if (!$publicRoot || !$path || strpos(strtolower($path), strtolower($publicRoot)) !== 0) {
            return null;
        }
        if (!is_file($path) || filesize($path) === 0) {
            return null;
        }

        $info = @getimagesize($path);
        if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return null;
        }

        // Foto asli bisa sampai 1 MB / 4000px; untuk cetak 3x4 cm cukup thumbnail ~400px.
        // Ini yang paling banyak memangkas ukuran & waktu render PDF.
        // null = gambar rusak / tidak bisa dibaca -> view pakai placeholder.
        return $this->thumbnailSertifikat($path);
    }

    /**
     * Bikin (dan cache) thumbnail JPEG lokal untuk foto sertifikat.
     */
    private function thumbnailSertifikat($path, $maxWidth = 400)
    {
        // tanpa GD tidak bisa divalidasi/diperkecil: pakai file aslinya
        if (!function_exists('imagecreatefromstring')) {
            return $path;
        }

        $cacheDir = storage_path('app/sertifikat-foto');
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            return null;
        }

        $thumbPath = $cacheDir . '/' . md5($path . '|' . @filemtime($path) . '|' . @filesize($path)) . '.jpg';
        if (is_file($thumbPath) && filesize($thumbPath) > 0) {
            return $thumbPath;
        }

        try {
            $contents = @file_get_contents($path);
            if ($contents === false) {
                return null;
            }
            $source = @imagecreatefromstring($contents);
            if (!$source) {
                return null;
            }

            $width = imagesx($source);
            $height = imagesy($source);
            if ($width < 1 || $height < 1) {
                imagedestroy($source);
                return null;
            }
            if ($width <= $maxWidth) {
                imagedestroy($source);
                return $path;
            }

            $targetWidth = $maxWidth;
            $targetHeight = max(1, (int) round($height * ($maxWidth / $width)));
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
            imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
            imagejpeg($target, $thumbPath, 85);
            imagedestroy($target);
            imagedestroy($source);

            return (is_file($thumbPath) && filesize($thumbPath) > 0) ? $thumbPath : $path;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Nilai memory_limit dalam byte (-1 = tanpa batas).
     */
    private function memoryLimitBytes()
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $value = (int) $limit;
        switch (strtolower(substr($limit, -1))) {
            case 'g':
                return $value * 1024 * 1024 * 1024;
            case 'm':
                return $value * 1024 * 1024;
            case 'k':
                return $value * 1024;
        }

        return $value;
    }

    public function jsonNilai($id)
    {
        $dataNilai = Nilai::select('nilai.*')->with(['data_peserta'])->where('id',$id);
        // if(request('ts_id')!=null) $dataNilai = $dataNilai->join('peserta','peserta.id','nilai.peserta_id')->where('peserta.ts_awal_id',request('ts_id'));
        if(request()->has('event_alias')){
            $event = EventMaster::where('event_alias',request('event_alias'))->first();
            $dataNilai = $dataNilai->where('event_id',$event->id);
        }
        $dataNilai = $dataNilai->first();
        return response()->json($dataNilai);
    }
    public function deleteNilai($id)
    {
        $delete = Nilai::where('id',$id)->delete();
        return redirect()->back()->with([
            'error'=>!$delete,
            'message'=>$delete?'Update Berhasil':'Update Gagal'
        ]);
    }
    public function updateNilai()
    {
        $this->nilai = new Nilai();
        if(!request()->has('id')) return redirect()->back()->with(['error'=>!$ins,'message'=>'Id tidak ditemukan']); 
        $params = array_filter(request()->all(),function($key){
            return in_array($key,$this->nilai->fillable)!==false;
        },ARRAY_FILTER_USE_KEY);
        if(request()->has('ts_akhir_id')){
            $dataNilai = Nilai::findOrFail(request('id'));
            Peserta::where('id',$dataNilai->peserta_id)->firstOrFail()->update(['ts_akhir_id'=>request('ts_akhir_id')]);
        }
        $params['updated_user']=auth()->user()->id;
        $ins = Nilai::where('id',request('id'))->firstOrFail()->update($params);
        return redirect()->back()->with([
            'error'=>!$ins,
            'message'=>$ins?'Update Berhasil':'Update Gagal'
        ]);
    }
}
