<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Helpers\SearchHelper;
use App\Models\Contact\Contact;
use Illuminate\Http\JsonResponse;
use App\Jobs\UpdateLastConsultedDate;
use Illuminate\Database\QueryException;
use App\Services\Contact\Contact\SetMeContact;
use Illuminate\Validation\ValidationException;
use App\Services\Contact\Contact\CreateContact;
use App\Services\Contact\Contact\UpdateContact;
use App\Services\Contact\Contact\DestroyContact;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\Contact\Contact\DeleteMeContact;
use App\Services\Contact\Contact\UpdateWorkInformation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Resources\Contact\Contact as ContactResource;
use App\Services\Contact\Contact\UpdateContactIntroduction;
use App\Services\Contact\Contact\UpdateContactFavoriteStatus;
use App\Services\Contact\Contact\UpdateContactPersonalNote;
use App\Services\Contact\Contact\UpdateContactFoodPreferences;

class ApiContactController extends ApiController
{
    /**
     * Instantiate a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('limitations')->only('setMe');
        parent::__construct();
    }

    /**
     * Get the list of the contacts.
     * We will only retrieve the contacts that are "real", not the partials
     * ones.
     *
     * Supports optional filtering via 'favorite' (favorite=1) and 'search'
     * (search=needle) query parameters, which can be combined. Pagination
     * and sorting behave exactly as before.
     *
     * @param  Request  $request
     * @return JsonResource|JsonResponse
     */
    public function index(Request $request)
    {
        if ($request->input('query')) {
            $needle = rawurldecode($request->input('query'));

            try {
                $contacts = SearchHelper::searchContacts(
                    $needle,
                    $this->sort,
                    $this->sortDirection
                )
                    ->real()
                    ->paginate($this->getLimitPerPage());
            } catch (QueryException $e) {
                return $this->respondInvalidQuery();
            }

            return ContactResource::collection($contacts)->additional([
                'meta' => [
                    'query' => $needle,
                ],
            ]);
        }

        try {
            $contacts = $this->filteredContactsQuery($request)
                            ->orderBy($this->sort, $this->sortDirection)
                            ->paginate($this->getLimitPerPage());
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return ContactResource::collection($contacts);
    }

    /**
     * Get the list of favorite contacts.
     * Reuses the same filtering logic as index(), forcing favorite=1, so
     * we don't duplicate query logic. Also supports ?search= to combine
     * both filters.
     *
     * @param  Request  $request
     * @return JsonResource|JsonResponse
     */
    public function favorites(Request $request)
    {
        $request->merge(['favorite' => 1]);

        try {
            $contacts = $this->filteredContactsQuery($request)
                            ->orderBy($this->sort, $this->sortDirection)
                            ->paginate($this->getLimitPerPage());
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return ContactResource::collection($contacts);
    }

    /**
     * Build the base "real + active" contacts query for the authenticated
     * account, applying optional 'search' and 'favorite' filters.
     *
     * Shared between index() and favorites() to avoid duplicating query
     * logic. Pagination/sorting are applied by the caller.
     *
     * @param  Request  $request
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function filteredContactsQuery(Request $request)
    {
        $contacts = auth()->user()->account->contacts()
                        ->real()
                        ->active();

        if ($request->filled('search')) {
            $needle = $request->input('search');
            $contacts = $contacts->where(function ($query) use ($needle) {
                $query->where('first_name', 'like', '%'.$needle.'%')
                    ->orWhere('last_name', 'like', '%'.$needle.'%')
                    ->orWhere('nickname', 'like', '%'.$needle.'%');
            });
        }

        if ($request->filled('favorite')) {
            $contacts = $contacts->where('is_favorite', filter_var($request->input('favorite'), FILTER_VALIDATE_BOOLEAN));
        }

        return $contacts;
    }

    /**
     * Get summary statistics about the authenticated account's contacts.
     * Uses count() aggregate queries only - never loads full contact rows
     * into memory.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function stats(Request $request)
    {
        $baseQuery = auth()->user()->account->contacts()->real()->active();

        $totalContacts = (clone $baseQuery)->count();
        $favoriteContacts = (clone $baseQuery)->where('is_favorite', true)->count();
        $contactsWithNotes = (clone $baseQuery)
            ->whereNotNull('personal_note')
            ->where('personal_note', '!=', '')
            ->count();

        return $this->respond([
            'total_contacts' => $totalContacts,
            'favorite_contacts' => $favoriteContacts,
            'contacts_with_notes' => $contactsWithNotes,
        ]);
    }

    /**
     * Get the detail of a given contact.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return ContactResource|JsonResponse
     */
    public function show(Request $request, int $id)
    {
        try {
            $contact = Contact::where('account_id', auth()->user()->account_id)
                ->where('id', $id)
                ->firstOrFail();
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        }

        UpdateLastConsultedDate::dispatch($contact);

        return new ContactResource($contact);
    }

    /**
     * Store the contact.
     *
     * @param  Request  $request
     * @return ContactResource|JsonResponse
     */
    public function store(Request $request)
    {
        try {
            $contact = app(CreateContact::class)->execute(
                $request->except(['account_id'])
                    +
                    [
                        'account_id' => auth()->user()->account_id,
                        'author_id' => auth()->user()->id,
                    ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Update the contact.
     *
     * @param  Request  $request
     * @return ContactResource|JsonResponse
     */
    public function update(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContact::class)->execute(
                $request->except(['account_id', 'contact_id'])
                    +
                    [
                        'contact_id' => $contactId,
                        'account_id' => auth()->user()->account_id,
                        'author_id' => auth()->user()->id,
                    ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Delete a contact.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function destroy(Request $request, $contactId)
    {
        $data = [
            'account_id' => auth()->user()->account_id,
            'contact_id' => $contactId,
        ];
        DestroyContact::dispatch($data);

        return $this->respondObjectDeleted($contactId);
    }

    /**
     * Set a contact as 'me'.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return string
     */
    public function setMe(Request $request, $contactId)
    {
        $data = [
            'contact_id' => $contactId,
            'account_id' => auth()->user()->account_id,
            'user_id' => auth()->user()->id,
        ];

        try {
            app(SetMeContact::class)->execute($data);
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        }

        return $this->respond(['true']);
    }

    /**
     * Removes contact as 'me' association.
     *
     * @param  Request  $request
     * @return string
     */
    public function removeMe(Request $request)
    {
        $data = [
            'account_id' => auth()->user()->account_id,
            'user_id' => auth()->user()->id,
        ];

        app(DeleteMeContact::class)->execute($data);

        return $this->respond(['true']);
    }

    /**
     * Set the contact career.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateWork(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateWorkInformation::class)->execute(
                $request->except(['account_id', 'contact_id'])
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                    'author_id' => auth()->user()->id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Set the contact food preferences.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateFoodPreferences(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactFoodPreferences::class)->execute(
                $request->except(['account_id', 'contact_id'])
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Set how you met the contact.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateIntroduction(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactIntroduction::class)->execute(
                $request->except(['account_id', 'contact_id'])
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Mark a contact as favorite.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function markFavorite(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactFavoriteStatus::class)->execute([
                'contact_id' => $contactId,
                'account_id' => auth()->user()->account_id,
                'author_id' => auth()->user()->id,
                'is_favorite' => true,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Remove a contact from favorites.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function unmarkFavorite(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactFavoriteStatus::class)->execute([
                'contact_id' => $contactId,
                'account_id' => auth()->user()->account_id,
                'author_id' => auth()->user()->id,
                'is_favorite' => false,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Toggle the favorite status of a contact.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function toggleFavorite(Request $request, $contactId)
    {
        try {
            $contact = Contact::where('account_id', auth()->user()->account_id)
                ->findOrFail($contactId);

            $contact = app(UpdateContactFavoriteStatus::class)->execute([
                'contact_id' => $contactId,
                'account_id' => auth()->user()->account_id,
                'author_id' => auth()->user()->id,
                'is_favorite' => ! $contact->is_favorite,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }

    /**
     * Update the personal note of a contact.
     *
     * @param  Request  $request
     * @param  int  $contactId
     * @return ContactResource|JsonResponse
     */
    public function updateNote(Request $request, $contactId)
    {
        try {
            $contact = app(UpdateContactPersonalNote::class)->execute(
                $request->only('personal_note')
                + [
                    'contact_id' => $contactId,
                    'account_id' => auth()->user()->account_id,
                    'author_id' => auth()->user()->id,
                ]
            );
        } catch (ModelNotFoundException $e) {
            return $this->respondNotFound();
        } catch (ValidationException $e) {
            return $this->respondValidatorFailed($e->validator);
        } catch (QueryException $e) {
            return $this->respondInvalidQuery();
        }

        return new ContactResource($contact);
    }
}