// Package protocol holds the agent's wire types (contracts/schemas/envelope.schema.json).
package protocol

import "encoding/json"

// Version is the only protocol version.
const Version = 1

// Error codes (envelope.schema.json#/$defs/errorCode).
const (
	CodeBadRequest         = "bad_request"
	CodeRequestTooLarge    = "request_too_large"
	CodeUnsupportedVersion = "unsupported_version"
	CodeUnknownOperation   = "unknown_operation"
	CodeInvalidParams      = "invalid_params"
	CodeUnauthorized       = "unauthorized"
	CodeForbidden          = "forbidden"
	CodeDeniedResource     = "denied_resource"
	CodeNotFound           = "not_found"
	CodeConflict           = "conflict"
	CodePreconditionFailed = "precondition_failed"
	CodeBusy               = "busy"
	CodeTimeout            = "timeout"
	CodeOperationFailed    = "operation_failed"
	CodeInternal           = "internal"
)

// Request is one client request.
type Request struct {
	V      int             `json:"v"`
	ID     string          `json:"id"`
	Op     string          `json:"op"`
	Params json.RawMessage `json:"params"`
}

// Response is the agent's answer.
type Response struct {
	V      int    `json:"v"`
	ID     string `json:"id"`
	OK     bool   `json:"ok"`
	Result any    `json:"result,omitempty"`
	Error  *Error `json:"error,omitempty"`
}

// Error is a structured, secret-free error.
type Error struct {
	Code    string         `json:"code"`
	Message string         `json:"message"`
	Details map[string]any `json:"details,omitempty"`
}

func (e *Error) Error() string { return e.Code + ": " + e.Message }

// Errorf builds an Error. The message must never contain a secret or a command line.
func Errorf(code, message string) *Error { return &Error{Code: code, Message: message} }

// WithDetails returns a copy of e carrying details.
func (e *Error) WithDetails(d map[string]any) *Error {
	c := *e
	c.Details = d
	return &c
}

// OK builds a success response.
func OK(id string, result any) Response {
	return Response{V: Version, ID: id, OK: true, Result: result}
}

// Fail builds an error response. id "-" is used when the request could not be read.
func Fail(id string, err *Error) Response {
	if id == "" {
		id = "-"
	}
	return Response{V: Version, ID: id, OK: false, Error: err}
}
