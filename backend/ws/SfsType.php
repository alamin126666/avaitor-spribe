<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * SFS2X data-type identifiers.
 *
 * Extracted verbatim from the client bundle:
 *   Object.freeze({NULL:0,BOOL:1,BYTE:2,SHORT:3,INT:4,LONG:5,FLOAT:6,DOUBLE:7,
 *                  UTF_STRING:8,BOOL_ARRAY:9,BYTE_ARRAY:10,SHORT_ARRAY:11,
 *                  INT_ARRAY:12,LONG_ARRAY:13,FLOAT_ARRAY:14,DOUBLE_ARRAY:15,
 *                  UTF_STRING_ARRAY:16,SFS_ARRAY:17,SFS_OBJECT:18,TEXT:20})
 */
final class SfsType
{
    public const NULL_T     = 0;
    public const BOOL       = 1;
    public const BYTE       = 2;
    public const SHORT      = 3;
    public const INT        = 4;
    public const LONG       = 5;
    public const FLOAT      = 6;
    public const DOUBLE     = 7;
    public const UTF_STRING = 8;
    public const BOOL_ARRAY = 9;
    public const BYTE_ARRAY = 10;
    public const SHORT_ARRAY = 11;
    public const INT_ARRAY  = 12;
    public const LONG_ARRAY = 13;
    public const FLOAT_ARRAY = 14;
    public const DOUBLE_ARRAY = 15;
    public const UTF_STRING_ARRAY = 16;
    public const SFS_ARRAY  = 17;
    public const SFS_OBJECT = 18;
    public const TEXT       = 20;

    /** Human-readable name, for logging. */
    public static function name(int $type): string
    {
        static $map = null;
        if ($map === null) {
            $map = [
                self::NULL_T => 'NULL',
                self::BOOL => 'BOOL',
                self::BYTE => 'BYTE',
                self::SHORT => 'SHORT',
                self::INT => 'INT',
                self::LONG => 'LONG',
                self::FLOAT => 'FLOAT',
                self::DOUBLE => 'DOUBLE',
                self::UTF_STRING => 'UTF_STRING',
                self::BOOL_ARRAY => 'BOOL_ARRAY',
                self::BYTE_ARRAY => 'BYTE_ARRAY',
                self::SHORT_ARRAY => 'SHORT_ARRAY',
                self::INT_ARRAY => 'INT_ARRAY',
                self::LONG_ARRAY => 'LONG_ARRAY',
                self::FLOAT_ARRAY => 'FLOAT_ARRAY',
                self::DOUBLE_ARRAY => 'DOUBLE_ARRAY',
                self::UTF_STRING_ARRAY => 'UTF_STRING_ARRAY',
                self::SFS_ARRAY => 'SFS_ARRAY',
                self::SFS_OBJECT => 'SFS_OBJECT',
                self::TEXT => 'TEXT',
            ];
        }
        return $map[$type] ?? ('UNKNOWN(' . $type . ')');
    }
}

/**
 * SFS2X protocol packet identifiers.
 *
 * Extracted verbatim from the client bundle:
 *   gt = Object.freeze({Handshake:0, Login:1, Logout:2, JoinRoom:4, CreateRoom:6,
 *        GenericMessage:7, ChangeRoomName:8, ChangeRoomPassword:9,
 *        SetRoomVariables:11, SetUserVariables:12, CallExtension:13, LeaveRoom:14,
 *        SubscribeRoomGroup:15, UnsubscribeRoomGroup:16, SpectatorToPlayer:17,
 *        PlayerToSpectator:18, ChangeRoomCapacity:19, KickUser:24, BanUser:25,
 *        FindRooms:27, FindUsers:28, PingPong:29, SetUserPosition:30,
 *        QuickJoinOrCreateRoom:31, InitBuddyList:200, ...})
 */
final class SfsPacket
{
    public const HANDSHAKE      = 0;
    public const LOGIN          = 1;
    public const LOGOUT         = 2;
    public const JOIN_ROOM      = 4;
    public const CREATE_ROOM    = 6;
    public const GENERIC_MESSAGE = 7;
    public const SET_ROOM_VARIABLES = 11;
    public const SET_USER_VARIABLES = 12;
    public const CALL_EXTENSION = 13;
    public const LEAVE_ROOM     = 14;
    public const SUBSCRIBE_ROOM_GROUP = 15;
    public const UNSUBSCRIBE_ROOM_GROUP = 16;
    public const KICK_USER      = 24;
    public const BAN_USER       = 25;
    public const FIND_ROOMS     = 27;
    public const FIND_USERS     = 28;
    public const PING_PONG      = 29;
    public const SET_USER_POSITION = 30;
    public const QUICK_JOIN_OR_CREATE_ROOM = 31;

    /** Controller id used by every extension request/response. */
    public const CTRL_EXTENSION = 1;

    /** Action id inside the extension controller. */
    public const ACTION_CALL_EXTENSION = 1;

    /** SFSObject keys used inside the packet body. */
    public const KEY_CONTROLLER = 'c';
    public const KEY_ACTION     = 'a';
    public const KEY_PARAMS     = 'p';

    /** Keys inside the CallExtension params object. */
    public const KEY_EXT_CMD    = 'c';
    public const KEY_EXT_ROOM   = 'r';
    public const KEY_EXT_PARAMS = 'p';

    public static function name(int $id): string
    {
        static $map = null;
        if ($map === null) {
            $map = [
                self::HANDSHAKE => 'Handshake',
                self::LOGIN => 'Login',
                self::LOGOUT => 'Logout',
                self::JOIN_ROOM => 'JoinRoom',
                self::CREATE_ROOM => 'CreateRoom',
                self::GENERIC_MESSAGE => 'GenericMessage',
                self::SET_ROOM_VARIABLES => 'SetRoomVariables',
                self::SET_USER_VARIABLES => 'SetUserVariables',
                self::CALL_EXTENSION => 'CallExtension',
                self::LEAVE_ROOM => 'LeaveRoom',
                self::SUBSCRIBE_ROOM_GROUP => 'SubscribeRoomGroup',
                self::UNSUBSCRIBE_ROOM_GROUP => 'UnsubscribeRoomGroup',
                self::KICK_USER => 'KickUser',
                self::BAN_USER => 'BanUser',
                self::FIND_ROOMS => 'FindRooms',
                self::FIND_USERS => 'FindUsers',
                self::PING_PONG => 'PingPong',
                self::SET_USER_POSITION => 'SetUserPosition',
                self::QUICK_JOIN_OR_CREATE_ROOM => 'QuickJoinOrCreateRoom',
            ];
        }
        return $map[$id] ?? ('Packet(' . $id . ')');
    }
}
