우체국 EMS 요금표 원본 데이터 (국제우편 요금표 > EMS 요금표)
================================================================

원본 URL : https://ems.epost.go.kr/front.EmsDeliveryDelivery02.postal
받은 날짜: 2026-12-03 (서버 응답 Date 헤더: Thu, 03 Dec 2026 07:05 GMT)

[접속 방법 / 주의]
- 이 환경에서 https://ems.epost.go.kr (443) 은 TLS 핸드셰이크 중 연결이 끊김
  (curl: (35) Recv failure: Connection reset by peer; 에이전트 프록시 사유
  ws_closed_mid_exchange). 동일 경로를 http:// 로 요청하니 200 OK.
  따라서 아래 모든 요청은 http://ems.epost.go.kr 로 받음.
- User-Agent: "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36"

[서류/비서류 요청 방법]
페이지 소스: <form name="fare" method="post" action="/front.EmsDeliveryDelivery02.postal">
안의 라디오 <input type="radio" name="paper" value="Y|N">. 라디오 클릭 시
reload_query() 가 폼을 submit(POST) 함. 표는 서버가 HTML 안에 직접 렌더링(AJAX 아님).
- 서류  : POST http://ems.epost.go.kr/front.EmsDeliveryDelivery02.postal  body: paper=Y
          (파라미터 없는 GET 도 기본값 서류(paper=Y checked)로 동일한 표를 반환)
- 비서류: POST http://ems.epost.go.kr/front.EmsDeliveryDelivery02.postal  body: paper=N
  curl -A "<UA>" -X POST --data "paper=N" http://ems.epost.go.kr/front.EmsDeliveryDelivery02.postal

[원본 HTML: raw/]
- raw/EmsDeliveryDelivery02.html  : 파라미터 없는 GET (서류 표가 기본 표시)
- raw/ems_doc_paperY.html         : POST paper=Y (서류)
- raw/ems_nondoc_paperN.html      : POST paper=N (비서류)

[결과 파일]
- ems_nondoc.csv : 비서류. 국가(열) 24개, 중량 행 63개 (0.5kg ~ 30kg)
- ems_doc.csv    : 서류.   국가(열) 24개, 중량 행 8개  (0.3kg ~ 2kg)
  ※ 서류 표는 페이지에 0.3kg 행부터 2kg 까지만 표시됨 (0.5kg 시작 아님). 페이지 그대로 저장.
- 열 순서는 페이지 표의 <th> 순서 그대로:
  호주,브라질,캐나다,중국,프랑스,독일,홍콩,인도네시아,일본,말레이시아,뉴질랜드,필리핀,
  러시아,싱가포르,스페인,대만,태국,영국,미국,베트남,1지역 국가,2지역 국가,3지역 국가,4지역 국가
  (마지막 4개는 페이지에 표시된 지역 열)
- 숫자는 페이지 값에서 쉼표만 제거. 숫자가 아닌 셀은 없었음. 그 외 가공 없음.
- 표는 HTML 안에 전체가 들어 있어 가로 스크롤로 가려진 열도 모두 포함됨.

[페이지 표시 기준일/시행일]
- 표 영역에 기준일·시행일 표기 없음.
- 표 하단 문구(페이지 그대로):
  서류  : "상기 국제우편 요금은 추가운송수수료 및 부가취급수수료가 제외된 것 으로 수수료 등이
           포함된 예상요금은 '요금계산기' 조회 결과를 참고바랍니다."
  비서류: "상기 국제우편(EMS 비서류) 요금은 추가운송수수료가 포함된 요금입니다."
  (공통) EMS방문수수료: 1회 방문 1통 당 3,000원, 추가 1통 당 1,000원, 최대 5,000원 등.

[다운로드 파일 '국제우편 요금표']
- 페이지 링크: /upFile/guide/2026emsPrice.pdf
- http://ems.epost.go.kr/upFile/guide/2026emsPrice.pdf  -> HTTP 404 (HTML 오류 페이지, 3337 bytes)
- https://ems.epost.go.kr/upFile/guide/2026emsPrice.pdf -> curl (35) Connection reset by peer
- 따라서 PDF 는 저장하지 못함.

[검증: 비서류]
  0.5kg 호주   기대 33500 / 실제 33500  일치
  0.5kg 브라질 기대 42000 / 실제 42000  일치
  0.5kg 캐나다 기대 30000 / 실제 30000  일치
  0.5kg 중국   기대 17500 / 실제 17500  일치
  0.5kg 일본   기대 26000 / 실제 26000  일치
  6kg   호주   기대 90500 / 실제 90500  일치
  -> 6건 모두 일치.
