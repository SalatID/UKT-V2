<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Peserta;
use App\Models\Komwil;
use App\Models\Unit;
use App\Models\Ts;
use App\Models\EventMaster;
use Validator;
use Str;
use Crypt;
use Barryvdh\DomPDF\Facade\Pdf;

class PesertaController extends Controller
{
    protected $peserta;
    public function __construct()
    {
        $this->peserta = new Peserta();
    }
    public function index()
    {
        $user       = auth()->user();
        $komwil_id  = request('komwil_id') ?: null;
        $unit_id    = request('unit_id') ?: null;
        $order_by   = request('order_by') ?: 'name';

        $dataPeserta = collect();

        if (count(request()->all()) > 0 || $user->event_id != null) {

            // data_event wajib di-eager-load, kalau tidak -> 1 query per baris (N+1)
            $dataPeserta = Peserta::with(['data_komwil', 'data_unit', 'data_ts', 'data_event']);

            if ($user->role !== 'SPADM') {
                if ($user->role == 'KOMWL' || $user->role == 'PJUNT') {
                    $dataPeserta->where('peserta.komwil_id', $user->komwil_id);
                    $komwil_id = $user->komwil_id;
                }
                if ($user->role == 'PJUNT') {
                    $dataPeserta->where('peserta.unit_id', $user->unit_id);
                    $unit_id = $user->unit_id;
                }
            }

            // filter hanya dari kolom yang memang bisa difilter
            $params = array_filter(request()->query(), function ($value, $key) {
                return $value !== null && $value !== '' && in_array($key, $this->peserta->fillable);
            }, ARRAY_FILTER_USE_BOTH);
            unset($params['no_peserta'], $params['foto']);
            if (request()->filled('ts_id')) {
                $params['ts_awal_id'] = request('ts_id');
            }
            if (count($params) > 0) {
                $dataPeserta->where($params);
            }

            $noPeserta = trim((string) request('no_peserta', ''));
            if ($noPeserta !== '') {
                $nomor = array_values(array_filter(
                    array_map(function ($value) {
                        return $this->nomorPeserta($value);
                    }, explode(',', $noPeserta)),
                    'strlen'
                ));
                if (count($nomor) > 0) {
                    $isIn = (string) request('innot', '1') === '1';
                    $dataPeserta->whereIn('peserta.no_peserta', $nomor, 'and', !$isIn);
                }
            }

            if (request()->filled('no_peserta_from') && request()->filled('no_peserta_to')) {
                $dataPeserta->whereBetween('peserta.no_peserta', [
                    $this->nomorPeserta(request('no_peserta_from')),
                    $this->nomorPeserta(request('no_peserta_to')),
                ]);
            }

            if (request()->filled('event_alias')) {
                $eventMaster = EventMaster::where('event_alias', request('event_alias'))->first();
                if ($eventMaster) {
                    $dataPeserta->where('peserta.event_id', $eventMaster->id);
                }
            }

            // urutkan langsung di SQL lewat subquery nama relasi (sebelumnya sort di PHP setelah ->get())
            $sortable = [
                'komwil' => [Komwil::class, 'komwil_id'],
                'unit'   => [Unit::class, 'unit_id'],
                'ts'     => [Ts::class, 'ts_awal_id'],
            ];
            if (isset($sortable[$order_by])) {
                [$sortModel, $foreignKey] = $sortable[$order_by];
                $sortTable = (new $sortModel)->getTable();
                $dataPeserta->orderByDesc(function ($query) use ($sortTable, $foreignKey) {
                    $query->select('name')
                        ->from($sortTable)
                        ->whereColumn("{$sortTable}.id", "peserta.{$foreignKey}")
                        ->whereNull("{$sortTable}.deleted_at")
                        ->limit(1);
                });
            }
            $dataPeserta = $dataPeserta->orderBy('peserta.name')->get();
        }

        $komwil = Komwil::orderBy('name')->get();

        $unitQuery = Unit::orderBy('name');
        if ($komwil_id) {
            $unitQuery->where('komwil_id', $komwil_id);
        }
        $unit = $unitQuery->get();
        // tetap tampilkan unit yang sedang difilter walau beda komwil (mis. URL lama / bookmark)
        if ($unit_id && !$unit->pluck('id')->map(fn ($id) => (string) $id)->contains((string) $unit_id)) {
            $selectedUnit = Unit::find($unit_id);
            if ($selectedUnit) {
                $unit = $unit->push($selectedUnit)->sortBy('name')->values();
            }
        }

        $ts = Ts::whereNotIn('id', [1])->get();
        $event = EventMaster::all();
        return view('admin.peserta.index',compact('dataPeserta','komwil','unit','ts','event','komwil_id','unit_id'));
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

    public function storePeserta()
    {
        // dd(request()->all());
        $validate = Validator::make(request()->all(),[
            'name'=>'required|max:200',
            'jenis_kelamin'=>'required|in:Laki-Laki,Perempuan',
            'penyakit_bawaan'=>'nullable|max:255',
            'ts_awal_id'=>'required',
            'komwil_id'=>'required',
            'unit_id'=>'required',
            'tempat_lahir'=>'required|max:100',
            'tgl_lahir'=>'required|max:20',
            'tingkat'=>'required'
        ]);
        
        if($validate->fails()){
            foreach($validate->errors()->getMessages() as $key =>$data){
                array_push($this->error,[
                    "name"=>$key,
                    "message"=>$data[0]
                ]);
            }
            return redirect()->back()->with([
                'error'=>true,
                'message'=>'The given data was invalid',
                'data'=>$this->error
            ]);
        }
        $params = array_filter(request()->all(),function($key){
            return in_array($key,$this->peserta->fillable)!==false;
        },ARRAY_FILTER_USE_KEY);
        $params['created_user']=auth()->user()->id??0;
        $event_data = auth()->user()->event_id??0;
        $params['event_id']=request()->has('event_id')?request('event_id'):$event_data;
        $params['no_peserta']=sprintf("%03d", (Peserta::where('event_id',$params['event_id'])->max('no_peserta')??0)+1);
        $foto = request()->file('foto');
        if($foto){
            $dir='foto_peserta/';
            $fielName = Str::random(15).'_'.str_replace(' ','-',request('name')).".".$foto->getClientOriginalExtension();
            $foto->move($dir,$fielName);
            $params['foto']=$dir.$fielName;
        }
        $ins = Peserta::create($params);
        if(Str::contains(request()->headers->get('referer'),'/event/registration')){
            $throw = [
                "no_peserta"=>$params['no_peserta'],
                "event_id"=>$params['event_id']
            ];
            return redirect()->route('self-peserta',[Crypt::encrypt(json_encode( $throw))]);
        }
        return redirect()->back()->with([
            'error'=>!$ins,
            'message'=>$ins?'Tambah Berhasil':'Tambah Gagal'
        ]);
    }
    public function jsonPeserta($id)
    {
        $peserta = Peserta::with(['data_komwil','data_ts'])->where(['id'=>$id]);
        if(auth()->user()->role!=='SPADM')$peserta = $peserta->where(['komwil_id'=>auth()->user()->komwil_id]);
        return response()->json($peserta->first());
    }

    public function updatePeserta()
    {
        if(!request()->has('id')) return redirect()->back()->with(['error'=>!$ins,'message'=>'Id tidak ditemukan']); 
        $params = array_filter(request()->all(),function($key){
            return in_array($key,$this->peserta->fillable)!==false;
        },ARRAY_FILTER_USE_KEY);
        $foto = request()->file('foto');
        if($foto){
            $dir='foto_peserta/';
            $fielName = Str::random(15).'_'.str_replace(' ','-',request('name')).".".$foto->getClientOriginalExtension();
            $foto->move($dir,$fielName);
            $params['foto']=$dir.$fielName;
        }
        $params['updated_user']=auth()->user()->id;
        $ins = Peserta::where('id',request('id'))->firstOrFail()->update($params);
        return redirect()->back()->with([
            'error'=>!$ins,
            'message'=>$ins?'Update Berhasil':'Update Gagal'
        ]);
    }
    public function deletePeserta($id)
    {
        $ins = Peserta::where('id',$id)->update([
            'deleted_at'=>date('Y-m-d H:i:s'),
            'deleted_user'=>auth()->user()->id
        ]);
        return redirect()->back()->with([
            'error'=>!$ins,
            'message'=>$ins?'Update Berhasil':'Update Gagal'
        ]);
    }
    public function cetakKartu()
    {
        if(!request()->has('id')) return false;
        $dataPeserta = Peserta::whereIn('id',explode(',',request('id')))->get();
        return Pdf::loadView('admin.peserta.kartuPeserta',compact('dataPeserta'))->setPaper('a4')->stream('kartupeserta.pdf');
        return view('admin.peserta.kartuPeserta',compact('dataPeserta'));
    }
}
