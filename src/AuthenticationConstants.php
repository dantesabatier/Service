<?php

declare(strict_types=1);

namespace Sabatier\Service;

/** @var string Key used to expose the authenticated user object in authentication responses */
const AuthenticationUserKey = "user";
/** @var string Key used to expose the issued authentication token in authentication responses */
const AuthenticationTokenKey = "token";
/** @var string Token scope value representing an access token */
const AuthenticationScopeAccess = "access";
/** @var string Token scope value representing a refresh token */
const AuthenticationScopeRefresh = "refresh";
/** @var string Key used to identify the refresh-token selector for rotation or lookup */
const AuthenticationRefreshSelector = "refresh";
/** @var string Name of the cookie that carries the refresh token */
const RefreshTokenCookieName = "refreshToken";
/** @var string Key used to track the refresh token version for rotation or invalidation */
const AuthenticationRefreshTokenVersionKey = "refreshTokenVersion";
/** @var string Session key that indicates whether the current session is authenticated */
const SessionAuthenticatedKey = "authenticated";
/** @var string Session key storing the authenticated user's identifier */
const SessionUserKey = "user";
/** @var string Key used to store the authenticated user's username */
const AuthenticationUsernameKey = "username";
/** @var string Key used to store the authenticated user's password */
const AuthenticationPasswordKey = "password";
/** @var string Key used to store the authenticated user's enabled/disabled state */
const AuthenticationIsEnabledKey = "isEnabled";
/** @var string Key used to store the authenticated user's assigned roles */
const AuthenticationRolesKey = "roles";
/** @var string Key used to identify the name of a role within the roles collection */
const AuthenticationRoleNameKey = "name";
/** @var string Key used to identify the name of an authorization within a role's authorizations */
const AuthenticationAuthorizationNameKey = "name";
/** @var string Key used to identify the type of an authorization within a role's authorizations */
const AuthenticationAuthorizationTypeKey = "type";
/** @var string Key used to identify the scope of an authorization within a role's authorizations */
const AuthenticationAuthorizationScopeKey = "scope";
