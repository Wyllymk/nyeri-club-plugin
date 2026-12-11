<?php
namespace NCA\Notifications\Gateways;

defined( 'ABSPATH' ) || exit;

interface GatewayInterface {
	public function configured(): bool;

	/** @return array{ok:bool,id:string,status:string,error:string} */
	public function send( string $to, string $message, string $sender ): array;

	/** Provider delivery report for one message. @return array{ok:bool,status:string,reason:string,error:string} */
	public function status( string $id ): array;

	/** @return array{ok:bool,balance:?float,currency:string,error:string} */
	public function balance(): array;
}
