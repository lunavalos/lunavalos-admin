<?php

namespace App\Http\Controllers;

use App\Jobs\PublishSocialPostJob;
use App\Models\Client;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialPostTarget;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class SocialController extends Controller implements HasMiddleware
{
    /**
     * El módulo de redes queda cerrado por permiso. Antes cualquier usuario
     * autenticado llegaba escribiendo la URL: el enlace del sidebar sí estaba
     * gateado con `Ver Social`, pero la ruta no validaba nada.
     *
     * `autorizarCliente()` sigue siendo necesario además de esto: el permiso
     * decide si entras al módulo, el scoping decide de qué cliente.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:Ver Social', only: ['index', 'show']),
            new Middleware('can:Gestionar Social', only: [
                'createPost', 'storePost', 'editPost', 'updatePost',
                'destroyPost', 'duplicatePost',
            ]),
            new Middleware('can:Publicar Social', only: ['publishNow']),
        ];
    }

    /**
     * Un usuario amarrado a un cliente (`users.client_id`) solo ve ese cliente.
     * Aplica a los usuarios del portal y a la cuenta que se entrega a los
     * revisores de plataforma, que entra al admin real: sin esto veía la lista
     * completa de clientes con sus publicaciones programadas, y podía publicar
     * en las páginas de un cliente que no le corresponde.
     *
     * Mismo criterio que `RecurringClientController`.
     */
    private function autorizarCliente(Client $client): void
    {
        $propio = request()->user()?->client_id;

        abort_if($propio !== null && $propio !== $client->id, 403, 'Acceso denegado.');
    }

    public function index()
    {
        $propio = request()->user()?->client_id;

        $clients = Client::query()
            // WhatsApp no es un SocialAccount (ver show()): un cliente que solo
            // tiene su WABA conectada también tiene que aparecer aquí, o su
            // tarjeta no existe aunque la conexión haya salido bien.
            ->where(fn ($q) => $q->whereHas('socialAccounts')->orWhereHas('whatsappNumbers'))
            ->when($propio, fn ($q) => $q->whereKey($propio))
            ->with(['socialAccounts:id,client_id,provider,name,status,avatar_url'])
            ->withCount(['whatsappNumbers as whatsapp_count' => fn ($q) => $q->where('is_active', true)])
            ->withCount([
                'socialPosts as scheduled_count' => fn ($q) => $q->where('status', SocialPost::STATUS_SCHEDULED),
                'socialPosts as published_count' => fn ($q) => $q->where('status', SocialPost::STATUS_PUBLISHED),
            ])
            ->orderBy('business_name')
            ->get();

        return Inertia::render('Social/Dashboard', [
            'clients' => $clients,
            'allClients' => Client::query()
                ->when($propio, fn ($q) => $q->whereKey($propio))
                ->orderBy('business_name')
                ->get(['id', 'business_name']),
        ]);
    }

    public function show(Client $client, Request $request)
    {
        $this->autorizarCliente($client);

        $month = $request->input('month', now()->format('Y-m'));
        $start = Carbon::parse($month . '-01')->startOfMonth();
        $end   = $start->copy()->endOfMonth();

        // La fecha con la que un post "vive" en el calendario: la programada si
        // la hay, la de publicación si se publicó, y si no la de creación.
        // Tiene que ser LA MISMA expresión que usa el frontend para colocarlo
        // en una celda; cuando no coincidían, un post publicado al momento
        // entraba en el mes pero no se pintaba en ningún día.
        $fecha = DB::raw('COALESCE(scheduled_at, published_at, created_at)');

        $accounts = $client->socialAccounts()->orderBy('provider')->get();
        $posts    = $client->socialPosts()
            ->with(['targets.account:id,provider,name'])
            ->whereBetween($fecha, [$start, $end])
            ->orderBy($fecha)
            ->get();

        return Inertia::render('Social/ClientShow', [
            'client'   => $client->only(['id', 'business_name', 'contact_name']),
            'accounts' => $accounts,
            'posts'    => $posts,
            'month'    => $start->format('Y-m'),
            'availableProviders' => SocialAccount::PROVIDERS,
            // WhatsApp no es un proveedor más de SocialAccount: se conecta por
            // Embedded Signup y devuelve una WABA con N números, no una cuenta.
            // Aquí solo viaja el resumen para poder mostrar el estado; el flujo
            // vive en su propia pantalla.
            'whatsappNumeros' => $client->whatsappNumbers()
                ->with('account:id,status')
                ->get()
                ->map(fn ($n) => [
                    'id'                   => $n->id,
                    'display_phone_number' => $n->display_phone_number,
                    'verified_name'        => $n->verified_name,
                    'quality_rating'       => $n->quality_rating,
                    'is_active'            => $n->is_active,
                    'account_status'       => $n->account?->status,
                ]),
        ]);
    }

    public function createPost(Client $client)
    {
        $this->autorizarCliente($client);

        $accounts = $client->socialAccounts()->where('status', 'active')->get();
        return Inertia::render('Social/PostComposer', [
            'client'   => $client->only(['id', 'business_name']),
            'accounts' => $accounts,
            'post'     => null,
        ]);
    }

    public function editPost(Client $client, SocialPost $post)
    {
        $this->autorizarCliente($client);

        abort_if($post->client_id !== $client->id, 404);
        // El nombre de la cuenta se muestra en el resumen de un post ya
        // publicado; sin esto solo habría el id.
        $post->load('targets.account:id,provider,name');

        return Inertia::render('Social/PostComposer', [
            'client'   => $client->only(['id', 'business_name']),
            'accounts' => $client->socialAccounts()->where('status', 'active')->get(),
            'post'     => $post,
        ]);
    }

    /**
     * Copia un post a un borrador nuevo.
     *
     * Un post publicado no se puede editar (`updatePost` responde 422), y el
     * motivo real por el que alguien lo abre es querer reutilizarlo. Duplicar
     * le da esa salida sin tocar lo que ya salió a las redes.
     */
    public function duplicatePost(Client $client, SocialPost $post, Request $request)
    {
        $this->autorizarCliente($client);

        abort_if($post->client_id !== $client->id, 404);

        $copia = DB::transaction(function () use ($post, $client, $request) {
            $copia = SocialPost::create([
                'client_id'  => $client->id,
                'title'      => $post->title,
                'body'       => $post->body,
                'media'      => $post->media,
                'options'    => $post->options,
                'status'     => SocialPost::STATUS_DRAFT,
                'created_by' => $request->user()->id,
            ]);

            foreach ($post->targets as $target) {
                SocialPostTarget::create([
                    'social_post_id'    => $copia->id,
                    'social_account_id' => $target->social_account_id,
                    'provider'          => $target->provider,
                    'status'            => SocialPostTarget::STATUS_PENDING,
                ]);
            }

            return $copia;
        });

        return redirect()->route('social.posts.edit', [$client->id, $copia->id])
            ->with('success', 'Copia creada como borrador.');
    }

    public function storePost(Client $client, Request $request)
    {
        $this->autorizarCliente($client);

        $data = $this->validatePost($request);

        $post = DB::transaction(function () use ($data, $client, $request) {
            $media = $this->storeMedia($request);

            $post = SocialPost::create([
                'client_id'    => $client->id,
                'title'        => $data['title'] ?? null,
                'body'         => $data['body'] ?? null,
                'media'        => $media,
                'options'      => $data['options'] ?? null,
                'scheduled_at' => $data['scheduled_at'] ?? null,
                'status'       => $data['action'] === 'publish_now'
                    ? SocialPost::STATUS_PUBLISHING
                    : (($data['scheduled_at'] ?? null) ? SocialPost::STATUS_SCHEDULED : SocialPost::STATUS_DRAFT),
                'created_by'   => $request->user()->id,
            ]);

            foreach ($data['account_ids'] as $accountId) {
                $account = SocialAccount::where('client_id', $client->id)->findOrFail($accountId);
                SocialPostTarget::create([
                    'social_post_id'    => $post->id,
                    'social_account_id' => $account->id,
                    'provider'          => $account->provider,
                    'status'            => SocialPostTarget::STATUS_PENDING,
                ]);
            }

            return $post;
        });

        if ($data['action'] === 'publish_now') {
            PublishSocialPostJob::dispatch($post->id);
        }

        return redirect()->route('social.clients.show', $client->id)
            ->with('success', $data['action'] === 'publish_now' ? 'Publicación en proceso. En unos momentos verás el resultado de cada red en la lista.' : 'Post guardado.');
    }

    public function updatePost(Client $client, SocialPost $post, Request $request)
    {
        $this->autorizarCliente($client);

        abort_if($post->client_id !== $client->id, 404);
        abort_if(in_array($post->status, [SocialPost::STATUS_PUBLISHED, SocialPost::STATUS_PUBLISHING], true),
            422, 'No se puede editar un post ya publicado o en publicación.');

        $data = $this->validatePost($request);

        DB::transaction(function () use ($data, $post, $request) {
            $media = $this->storeMedia($request, $post);

            $post->update([
                'title'        => $data['title'] ?? null,
                'body'         => $data['body'] ?? null,
                'media'        => $media,
                'options'      => $data['options'] ?? null,
                'scheduled_at' => $data['scheduled_at'] ?? null,
                'status'       => ($data['scheduled_at'] ?? null) ? SocialPost::STATUS_SCHEDULED : SocialPost::STATUS_DRAFT,
            ]);

            $post->targets()->delete();
            foreach ($data['account_ids'] as $accountId) {
                $account = SocialAccount::where('client_id', $post->client_id)->findOrFail($accountId);
                SocialPostTarget::create([
                    'social_post_id'    => $post->id,
                    'social_account_id' => $account->id,
                    'provider'          => $account->provider,
                    'status'            => SocialPostTarget::STATUS_PENDING,
                ]);
            }
        });

        if ($data['action'] === 'publish_now') {
            $post->update(['status' => SocialPost::STATUS_PUBLISHING]);
            PublishSocialPostJob::dispatch($post->id);
        }

        return redirect()->route('social.clients.show', $client->id)->with('success', 'Post actualizado.');
    }

    public function destroyPost(Client $client, SocialPost $post)
    {
        $this->autorizarCliente($client);

        abort_if($post->client_id !== $client->id, 404);
        abort_if($post->status === SocialPost::STATUS_PUBLISHED, 422, 'No se puede eliminar un post publicado.');
        $post->delete();
        return back()->with('success', 'Post eliminado.');
    }

    public function publishNow(Client $client, SocialPost $post)
    {
        $this->autorizarCliente($client);

        abort_if($post->client_id !== $client->id, 404);
        $post->update(['status' => SocialPost::STATUS_PUBLISHING]);
        PublishSocialPostJob::dispatch($post->id);
        return back()->with('success', 'Publicación en proceso. En unos momentos verás el resultado de cada red en la lista.');
    }

    private function validatePost(Request $request): array
    {
        $data = $this->validarCamposPost($request);

        // El compositor manda ISO 8601 en UTC, pero Eloquent no convierte zonas
        // horarias al guardar: si llegara con offset (o sin zona) se guardaría
        // la hora de pared tal cual. Normalizamos a la zona de la app (UTC)
        // para que el programador compare contra la hora correcta.
        if (!empty($data['scheduled_at'])) {
            $data['scheduled_at'] = Carbon::parse($data['scheduled_at'])
                ->setTimezone(config('app.timezone'));
        }

        return $data;
    }

    private function validarCamposPost(Request $request): array
    {
        return $request->validate([
            'title'         => 'nullable|string|max:255',
            'body'          => 'nullable|string|max:10000',
            'scheduled_at'  => 'nullable|date',
            'account_ids'   => 'required|array|min:1',
            'account_ids.*' => 'integer|exists:social_accounts,id',
            'action'        => 'required|in:save_draft,schedule,publish_now',
            'media.*'       => 'nullable|file|max:204800', // 200 MB

            // Portada del video (reels, shorts, videos de Facebook). Se guarda
            // dentro de `media` con role=cover y nunca se publica como
            // contenido. 5 MB cubre de sobra un 1080x1920.
            'cover'         => 'nullable|image|max:5120',
            'remove_cover'  => 'nullable|boolean',

            // Per-provider options (todas opcionales; los publishers leen lo que necesitan).
            'options'                          => 'nullable|array',
            'options.youtube_type'             => 'nullable|in:video,short',
            'options.youtube_privacy'          => 'nullable|in:public,unlisted,private',
            'options.youtube_category_id'      => 'nullable|string|max:8',
            'options.facebook_type'            => 'nullable|in:post,photo,reel,video',
            'options.instagram_type'           => 'nullable|in:feed,reel,story',
            'options.tiktok_type'              => 'nullable|in:video,draft',
            'options.tiktok_privacy'           => 'nullable|in:PUBLIC_TO_EVERYONE,MUTUAL_FOLLOW_FRIENDS,SELF_ONLY',
            'options.tiktok_disable_comment'   => 'nullable|boolean',
            'options.tiktok_disable_duet'      => 'nullable|boolean',
            'options.tiktok_disable_stitch'    => 'nullable|boolean',
            'options.linkedin_type'            => 'nullable|in:text,image,article',
            'options.linkedin_alt_text'        => 'nullable|string|max:200',
            'options.linkedin_article_url'     => 'nullable|url|max:2048',
            // Segundo del video que TikTok —y las demás, si no hay portada—
            // usa de carátula. En milisegundos, como lo pide la API.
            'options.cover_timestamp_ms'       => 'nullable|integer|min:0|max:600000',
        ], [
            'account_ids.required' => 'Selecciona al menos una cuenta para publicar.',
            'account_ids.min'      => 'Selecciona al menos una cuenta para publicar.',
            'cover.image'          => 'La portada tiene que ser una imagen (JPG o PNG).',
            'cover.max'            => 'La portada no puede pesar más de 5 MB.',
        ]);
    }

    /**
     * Deja en `media` los adjuntos del post más, al final, la portada.
     *
     * Recibe el post al editar porque los dos campos se conservan por separado:
     * cambiar solo la portada no debe borrar el video, y volver a subir el
     * video no debe borrar la portada. Con un único arreglo y el fallback de
     * antes (`?: $post->media`) cualquiera de las dos cosas perdía la otra.
     */
    private function storeMedia(Request $request, ?SocialPost $post = null): array
    {
        $principales = [];
        foreach ((array) $request->file('media', []) as $file) {
            if (!$file) continue;
            $path = $file->store('social', 'public');
            $principales[] = ['path' => $path, 'mime' => $file->getMimeType(), 'name' => $file->getClientOriginalName()];
        }

        if (!$principales && $post) {
            $principales = $post->mediaPrincipal();
        }

        $portada = null;
        if ($archivo = $request->file('cover')) {
            $path    = $archivo->store('social', 'public');
            $portada = [
                'path' => $path,
                'mime' => $archivo->getMimeType(),
                'name' => $archivo->getClientOriginalName(),
                'role' => SocialPost::ROLE_COVER,
            ];
        } elseif ($post && !$request->boolean('remove_cover')) {
            $portada = $post->portada();
        }

        return $portada ? [...$principales, $portada] : $principales;
    }
}
