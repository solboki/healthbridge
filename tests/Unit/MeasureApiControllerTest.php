<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Controller\MeasureApiController;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class MeasureApiControllerTest extends TestCase {
	public function testParseDate(): void {
		self::assertNull(MeasureApiController::parseDate(null));
		self::assertSame(1700000000, MeasureApiController::parseDate('1700000000'));
		self::assertSame(1767225600, MeasureApiController::parseDate('2026-01-01T00:00:00Z'));
		self::assertNull(MeasureApiController::parseDate('not a date'));
	}

	public function testIndexOnlyQueriesTheAuthenticatedUser(): void {
		$measure = new Measure();
		$measure->setUserId('alice');
		$measure->setProvider('withings');
		$measure->setType('weight');
		$measure->setValue(72.4);
		$measure->setUnit('kg');
		$measure->setMeasuredAt(1767225600);

		$mapper = $this->createMock(MeasureMapper::class);
		$mapper->expects(self::once())->method('findForUser')
			->with('alice', 'weight', null, null, 5000, 0)
			->willReturn([$measure]);

		$controller = new MeasureApiController($this->createMock(IRequest::class), 'alice', $mapper);
		$data = $controller->index('weight', null, null, 999999, -5)->getData();

		self::assertSame([[
			'type' => 'weight',
			'value' => 72.4,
			'unit' => 'kg',
			'measured_at' => '2026-01-01T00:00:00Z',
			'provider' => 'withings',
		]], $data['measures']);
		self::assertArrayNotHasKey('user_id', $data['measures'][0]);
	}

	public function testUnknownTypeIsRejected(): void {
		$mapper = $this->createMock(MeasureMapper::class);
		$mapper->expects(self::never())->method('findForUser');
		$controller = new MeasureApiController($this->createMock(IRequest::class), 'alice', $mapper);

		self::assertSame(400, $controller->index('password')->getStatus());
	}

	public function testAnonymousCallerGetsNothing(): void {
		$mapper = $this->createMock(MeasureMapper::class);
		$mapper->expects(self::never())->method('findForUser');
		$controller = new MeasureApiController($this->createMock(IRequest::class), null, $mapper);

		self::assertSame(401, $controller->index()->getStatus());
	}
}
