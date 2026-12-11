<?php

declare(strict_types=1);

/**
 * Alle API-Routen liegen unter /apps/familytable/api/v1/...
 * Sie werden von der Weboberfläche (Sitzung + CSRF-Token) und von
 * externen Apps (Basic Auth mit App-Passwort + Header OCS-APIREQUEST: true)
 * gleichermaßen genutzt.
 */

$f = '/api/v1/families/{familyId}';

return [
    'routes' => [
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],

        ['name' => 'api#me', 'url' => '/api/v1/me', 'verb' => 'GET'],
        ['name' => 'api#groups', 'url' => '/api/v1/groups', 'verb' => 'GET'],
        ['name' => 'api#families', 'url' => '/api/v1/families', 'verb' => 'GET'],
        ['name' => 'api#createFamily', 'url' => '/api/v1/families', 'verb' => 'POST'],
        ['name' => 'api#family', 'url' => $f, 'verb' => 'GET'],
        ['name' => 'api#updateFamily', 'url' => $f, 'verb' => 'PUT'],
        ['name' => 'api#deleteFamily', 'url' => $f, 'verb' => 'DELETE'],
        ['name' => 'api#setParents', 'url' => $f . '/parents', 'verb' => 'PUT'],
        ['name' => 'api#addMember', 'url' => $f . '/members', 'verb' => 'POST'],
        ['name' => 'api#importGroupMembers', 'url' => $f . '/members/import-group', 'verb' => 'POST'],
        ['name' => 'api#updateMember', 'url' => $f . '/members/{memberUid}', 'verb' => 'PUT'],
        ['name' => 'api#removeMember', 'url' => $f . '/members/{memberUid}', 'verb' => 'DELETE'],
        ['name' => 'api#searchUsers', 'url' => $f . '/users', 'verb' => 'GET'],

        ['name' => 'api#plan', 'url' => $f . '/plan', 'verb' => 'GET'],
        ['name' => 'api#propose', 'url' => $f . '/proposals', 'verb' => 'POST'],
        ['name' => 'api#deleteProposal', 'url' => $f . '/proposals/{proposalId}', 'verb' => 'DELETE'],
        ['name' => 'api#vote', 'url' => $f . '/proposals/{proposalId}/vote', 'verb' => 'POST'],
        ['name' => 'api#unvote', 'url' => $f . '/proposals/{proposalId}/vote', 'verb' => 'DELETE'],
        ['name' => 'api#decide', 'url' => $f . '/decisions', 'verb' => 'POST'],
        ['name' => 'api#decideLeaders', 'url' => $f . '/plan/decide-leaders', 'verb' => 'POST'],
        ['name' => 'api#undecideOne', 'url' => $f . '/decisions/{decisionId}', 'verb' => 'DELETE',
            'requirements' => ['decisionId' => '\d+']],
        ['name' => 'api#undecide', 'url' => $f . '/decisions/{date}/{meal}', 'verb' => 'DELETE',
            'requirements' => ['date' => '\d{4}-\d{2}-\d{2}', 'meal' => '\d+']],

        ['name' => 'api#shopping', 'url' => $f . '/shopping', 'verb' => 'GET'],
        ['name' => 'api#addItem', 'url' => $f . '/shopping/items', 'verb' => 'POST'],
        ['name' => 'api#updateItem', 'url' => $f . '/shopping/items/{itemId}', 'verb' => 'PATCH'],
        ['name' => 'api#updateItem', 'url' => $f . '/shopping/items/{itemId}', 'verb' => 'PUT', 'postfix' => 'put'],
        ['name' => 'api#deleteItem', 'url' => $f . '/shopping/items/{itemId}', 'verb' => 'DELETE'],
        ['name' => 'api#clearDone', 'url' => $f . '/shopping/clear-done', 'verb' => 'POST'],
        ['name' => 'api#acceptSuggestion', 'url' => $f . '/shopping/suggestions/{itemId}/accept', 'verb' => 'POST'],
        ['name' => 'api#dismissSuggestion', 'url' => $f . '/shopping/suggestions/{itemId}/dismiss', 'verb' => 'POST'],
        ['name' => 'api#acceptAllSuggestions', 'url' => $f . '/shopping/suggestions/accept-all', 'verb' => 'POST'],
        ['name' => 'api#syncShopping', 'url' => $f . '/shopping/sync', 'verb' => 'POST'],
        ['name' => 'api#shoppingLists', 'url' => $f . '/shopping/lists', 'verb' => 'GET'],
        ['name' => 'api#createShoppingList', 'url' => $f . '/shopping/lists', 'verb' => 'POST'],
        ['name' => 'api#updateShoppingList', 'url' => $f . '/shopping/lists/{listId}', 'verb' => 'PUT'],
        ['name' => 'api#deleteShoppingList', 'url' => $f . '/shopping/lists/{listId}', 'verb' => 'DELETE'],
        ['name' => 'api#groceriesLists', 'url' => $f . '/groceries/lists', 'verb' => 'GET'],
        ['name' => 'api#setShoppingDeadline', 'url' => $f . '/shopping/deadline', 'verb' => 'PUT'],

        ['name' => 'api#shoppingSuggest', 'url' => $f . '/shopping/suggest', 'verb' => 'GET'],
        ['name' => 'api#shoppingUsage', 'url' => $f . '/shopping/usage', 'verb' => 'GET'],
        ['name' => 'api#forgetHistory', 'url' => $f . '/shopping/history/forget', 'verb' => 'POST'],
        ['name' => 'api#catalog', 'url' => '/api/v1/catalog', 'verb' => 'GET'],


        ['name' => 'api#cookbookSearch', 'url' => $f . '/cookbook/search', 'verb' => 'GET'],
        ['name' => 'api#cookbookRecipe', 'url' => $f . '/cookbook/recipes/{recipeId}', 'verb' => 'GET'],
        ['name' => 'api#setCookbook', 'url' => $f . '/cookbook', 'verb' => 'PUT'],
    ],
];
